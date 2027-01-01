---
title: Infolists
---

## Introduction

Entries display read-only values in a [schema](../schemas/overview), on their own or alongside fields and layout components. To display a status or boolean, use an [icon entry](icon-entry). To display a swatch or palette, use a [color entry](color-entry). To display images, such as avatars, use an [image entry](image-entry). To display a collection or related records, or to preview a repeater, use a [repeatable entry](repeatable-entry). To display named values, such as metadata, use a [key-value entry](key-value-entry).

`infolists.NewTextEntry()` displays a labelled value as plain text. Its name is a dot-separated path into the schema's map subject, with zero-based list indices:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema(
	infolists.NewTextEntry("customer.contacts.0.display_name"),
).
	Subject(filament.NewMapSubject(map[string]any{
		"customer": map[string]any{"contacts": []any{map[string]any{"display_name": "Ada"}}},
	}))
```

The entry displays “Ada” under “Display name”. When an entry needs a [component key](../schemas/overview#setting-component-keys), for example for slots, polling or lazy loading, it uses its name. Use `Key()` to distinguish it from another component with the same key.

Dots descend into `map[string]any` and `[]any`, not struct fields, so read a struct with a [`State()` callback](#reading-a-subject-and-related-data). A segment such as `01` selects a map key, not a list item. `infolists.NewTextEntry()` panics on names with blank segments, or that generate a blank label, such as `___`.

An entry selects a string, finite number, boolean or `nil`, or a [list of them](text-entry#listing-multiple-values), and selecting a record or map fails rendering. Filament sends only that value to the browser, so authorize access before returning data.

Integers outside JavaScript's safe range, including integer `json.Number` values, reach the browser as strings, but callbacks receive the Go value. When decoding JSON for `NewMapSubject()`, use `Decoder.UseNumber()` to preserve large identifiers.

A fixed or callback `Hidden()` or `Visible()` keeps the entry out of the browser, but an expression only hides it there. Neither authorizes access to data.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

## Sharing a subject and nesting entries

To share a map across a schema's components, use `Subject()`. `StatePath()` scopes a layout's entries and fields, and `InlineLabel(true)` on a schema puts labels beside values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewSchema(
	schemas.NewSection("Account").
		StatePath("account").
		Schema([]filament.Component{
			infolists.NewTextEntry("name"),
			schemas.NewSection("Primary contact").
				StatePath("contacts.0").
				Schema([]filament.Component{
					infolists.NewTextEntry("name"),
					infolists.NewTextEntry("city").
						InlineLabel(false),
				}),
		}),
).
	Subject(filament.NewMapSubject(map[string]any{
		"account": map[string]any{
			"name":     "Acme",
			"contacts": []any{map[string]any{"name": "Ada", "city": "Bath"}},
		},
	})).
	InlineLabel(true)
```

The paths combine, so the inner name reads `account.contacts.0.name`, “Ada”. Callbacks still receive the whole subject.

A new subject starts lookups at its root. A schema with its own subject reads from it, even inside a [form preview](#showing-entries-alongside-fields), unless you also call `FromState(true)` on that schema.

A slot adds its name to the path. A form starts fresh, even inside a section, so bind its subject on the form or its schema.

`InlineLabel(false)` overrides an inherited `true`. `WithoutSubject()` clears the subject.

## Setting defaults and placeholders

`State()` sets an entry's value instead of looking it up, without writing to the form. `Default()` sets it when the state is missing or blank, and `Placeholder()` displays text when there's still no value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("plan").
	State(nil).
	Default("Standard").
	Tooltip(func(ctx *filament.Context) (string, error) {
		plan, _ := ctx.EntryState().(string)

		return "Current plan: " + plan, nil
	})

infolists.NewTextEntry("account_manager").
	Placeholder("Unassigned")
```

Even `State(nil)` skips the lookup, and `0` and `false` count as values. Callbacks such as `Tooltip()` read the value, with its Go type, from `ctx.EntryState()`, including a default but not a placeholder.

<DynamicSetting language="go" methods="State() Default()" expressions="browser" />

<DynamicSetting language="go" methods="Placeholder() Tooltip()" expressions="browser" />

`State()` and `Default()` callbacks return `(any, error)`.

## Reading a subject and related data

An entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. Each segment selects a key or list index of a `map[string]any` subject, and a missing path gives `nil` without falling back to a parent subject or the form.

For request-specific values, bind `NewSubject[map[string]any]()` with a [resolver](../forms/subjects#resolving-and-authorizing-an-existing-record). For a struct, bind a typed subject and select the value in a `State()` callback. Here a section shows the author, and an entry shows one of their posts, from resolvers that authorize each record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type Author struct {
	Name string
}

type Post struct {
	Title string
}

func authorDetails(
	resolveAuthor func(*filament.Context) (*Author, error),
	resolvePost func(*filament.Context) (*Post, error),
) *schemas.Section {
	return schemas.NewSection("Author").
		Subject(filament.NewSubject[Author]().
			ResolveUsing(resolveAuthor)).
		Schema([]filament.Component{
			infolists.NewTextEntry("title").
				Subject(filament.NewSubject[Post]().
					ResolveUsing(resolvePost)).
				State(func(ctx *filament.Context) (any, error) {
					post, err := ctx.Subject[Post]()
					if err != nil || post == nil {
						return nil, err
					}

					return post.Title, nil
				}).
				Tooltip(func(ctx *filament.Context) (string, error) {
					author, err := ctx.ParentSubject[Author]()
					if err != nil || author == nil {
						return "", err
					}

					return "By " + author.Name, nil
				}),
		})
}
```

The entry's callbacks read the post with `ctx.Subject[Post]()` and the author with `ctx.ParentSubject[Author]()`, and a `State()` callback may read either. Load the relationships you need before rendering to avoid a query per entry.

A repeater's items inherit the surrounding subject, so bind a subject on the item schema, whose resolver can read `ctx.ItemKey()` and `ctx.ItemIndex()`, to display a different one per item. In a [relationship repeater](../forms/persistence#saving-owned-relationships), each saved item's subject is its related record, and a new item may have none. Item keys and form values come from the browser, so they don't prove access.

## Reading a resource record

Pass `GetRecordSubject()` to `Subject()` to use the registered resource's record access checks. Declare the [relationship](../tables/overview#displaying-data-from-relationships) and its readable attributes on the resource:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

type Owner struct {
	ID int64
	Name, Email string
}

type Project struct {
	ID, OwnerID int64
	Owner *Owner `model:"belongs_to"`
}

var projects = filament.NewResource[Project]().
	Relationships(filament.NewRelationship[Owner]("owner")).
	Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("owner.name"),
		filament.NewAttribute("owner.email"),
	})

func Details(id int64) *filament.Schema {
	return filament.NewSchema(
		infolists.NewTextEntry("owner.name"),
		infolists.NewTextEntry("owner.email"),
	).
		Subject(projects.GetRecordSubject(id))
}
```

The entries share one owner lookup. A lazy-loaded section waits until you request it before reading the record. To resolve the key per request, pass a `func(*filament.Context) (any, error)` to `GetRecordSubject()`.

For a `has_many` or `belongs_to_many` relationship, use the same dot notation to display a list. For example, allow `tasks` in `Relationships()` and `tasks.title` in `Attributes()`, then use `infolists.NewTextEntry("tasks.title")`. A list holds one value per related record, including blank ones, so a [`State()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. Text entries leave blank items out.

### Loading attributes for a calculation

Use `Requires()` to select the readable attributes a calculation needs. For example, add `Budget int64` to `Project`, allow `budget` on the resource and display only whether the project has funding:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("funded").
	Requires("budget").
	State(func(ctx *filament.Context) (any, error) {
		project, err := ctx.Subject[map[string]any]()
		if err != nil || project == nil {
			return nil, err
		}

		budget, ok := (*project)["budget"].(int64)
		if !ok {
			return nil, nil
		}

		return budget > 0, nil
	})
```

By default, a `State()` callback receives all readable attributes. Use `WithoutRequires()` to restore that default.

<DynamicSetting language="go" methods="Requires()" expressions="none" />

## Loading entry state lazily

Use `LazyLoadedState(true)` to show the label immediately and load an expensive value when it scrolls into view:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/httpclient"
)

infolists.NewTextEntry("score").
	Requires("id").
	State(func(ctx *filament.Context) (any, error) {
		project, err := ctx.Subject[map[string]any]()
		if err != nil || project == nil {
			return nil, err
		}

		report, err := httpclient.QueryParam("project", fmt.Sprint((*project)["id"])).
			GetJSON[map[string]any](ctx, "https://reports.example.com/score")

		return report["score"], err
	}).
	LazyLoadedState(true).
	Suffix("%")
```

Pass a callback to `LazyLoadedState()` to defer the value only when it returns `true`. Use `LazyLoadedState(false)` to load the value immediately and clear its group and result key.

<DynamicSetting language="go" methods="LazyLoadedState()" expressions="none" />

Each entry loads independently unless you group it. Users can retry a temporary failure without losing form edits, so loaders must only read data the user can access and never write to the form or database.

Use the subject instead of the deferred value for visibility, labels, actions, conditions, group names and keys. Outside the deferred render, `ResolveState()` returns `nil`.

For [resource records](#reading-a-resource-record), declare the attributes your condition, label, group name or result key needs with `Requires()`. Filament reads those attributes before loading the value.

### Grouping lazy-loaded entry state

To fetch several values in one request, pass the same `filament.LazyLoadedStateGroup` to each entry with `LazyLoadedStateGroup()`. When the first entry comes into view, the group loads its mounted entries in the same page, form or dialog:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/httpclient"
)

var metrics = filament.NewLazyLoadedStateGroup("metrics").
	State(func(ctx *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
		project, err := ctx.Subject[map[string]any]()
		if err != nil || project == nil {
			return nil, err
		}

		return httpclient.QueryParam("project", fmt.Sprint((*project)["id"])).
			GetJSON[map[string]any](ctx, "https://reports.example.com/metrics")
	})

var score = infolists.NewTextEntry("score").
	Requires("id").
	LazyLoadedStateGroup(metrics).
	Suffix("%")

var rank = infolists.NewTextEntry("rank").
	Requires("id").
	LazyLoadedStateGroup(metrics).
	Placeholder("Unranked")
```

Return raw values keyed by entry name, such as `map[string]any{"score": 92, "rank": nil}`. Filament skips individual `State()` callbacks and applies each entry's defaults and formatting. Missing or duplicate keys fail the load. `0`, `false` and `nil` are valid results.

Filament checks access to each entry before calling the loader. It rejects the whole request if any entry is missing or no longer accessible, or if the group exceeds 500 entries.

The callback receives the first entry's `ctx`, and `records` holds each entry's `ctx` by the group's result keys. For [resource records](#reading-a-resource-record), use `Requires()` on each entry to select the attributes it needs.

Grouping enables lazy loading. You can set a condition with `LazyLoadedState()` before or after setting the group. `WithoutLazyLoadedStateGroup()` removes the group and keeps any condition you set.

### Grouping entries across records

Inside a [repeatable entry](repeatable-entry), use `LazyLoadedStateKey()` to give each project a unique result key. This key identifies a value in the response, independently of the entry's component key:

```go
import (
	"fmt"
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/httpclient"
)

func projectID(ctx *filament.Context) (string, error) {
	project, err := ctx.Subject[map[string]any]()
	if err != nil || project == nil {
		return "", err
	}

	return fmt.Sprint((*project)["id"]), nil
}

var scores = filament.NewLazyLoadedStateGroup("scores").
	State(func(ctx *filament.Context, records map[string]*filament.Context) (map[string]any, error) {
		ids := url.Values{}
		for id := range records {
			ids.Add("projects[]", id)
		}

		return httpclient.Query(ids).GetJSON[map[string]any](ctx, "https://reports.example.com/scores")
	})

var projects = infolists.NewRepeatableEntry("projects").
	Schema([]filament.Component{
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("score").
			LazyLoadedStateGroup(scores).
			LazyLoadedStateKey(projectID),
	})
```

Return one score per project ID. The group name and result key can each be a string or a callback evaluated for the entry. Use `WithoutLazyLoadedStateKey()` to key the value by the entry's name again.

If rows without an `id` key or `ID` field can change on the server between requests, key the map by record or use a group with a unique result key for each record.

## Reusing a value in callbacks

`ResolveState(ctx)` calculates an entry's value in the current scope, including its default. Here other callbacks use it to hide an unassigned plan and add support instructions:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func planDetails() *filament.Schema {
	plan := infolists.NewTextEntry("plan")

	return filament.NewSchema(
		plan.
			Visible(func(ctx *filament.Context) (bool, error) {
				state, err := plan.ResolveState(ctx)

				return state != nil, err
			}).
			BelowContent(func(ctx *filament.Context) ([]string, error) {
				state, err := plan.ResolveState(ctx)
				if err != nil || state != "Enterprise" {
					return nil, err
				}

				return []string{"Contact your dedicated support team."}, nil
			}),
		schemas.NewText("Choose a plan to continue.").
			Visible(func(ctx *filament.Context) (bool, error) {
				state, err := plan.ResolveState(ctx)

				return state == nil, err
			}),
	).
		Subject(filament.NewMapSubject(map[string]any{"plan": "Enterprise"}))
}
```

It doesn't render the entry, check its visibility or authorize access. Keep the calculation read-only, and use `ctx.EntryState()` instead in the entry's own presentation callbacks.

In a repeater's `Deletable()` and `Cloneable()` callbacks, `ResolveState(ctx)` uses each item's schema settings.

## Presenting the value

`Label()` replaces the label generated from the name's last segment. `HiddenLabel(true)` hides it visually but keeps it for screen readers, and `InlineLabel(true)` puts it beside the value:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("account_owner").
	State("Ada").
	Label("Owner").
	InlineLabel(true).
	AlignEnd().
	Tooltip("View profile").
	URL("/people/42").
	OpenURLInNewTab(true)
```

To align the value, use `AlignStart()` (the default), `AlignCenter()`, `AlignEnd()`, `AlignLeft()`, `AlignRight()`, `AlignJustify()` or `AlignBetween()`, or pass a `filament.Alignment` constant, such as `filament.AlignmentEnd`, to `Alignment()`. The shortcuts take no argument, so use `Alignment()` for a callback or expression. `OpenURLInNewTab(true)` opens the link in a new tab, and `false` undoes `HiddenLabel()`, `InlineLabel()` or `OpenURLInNewTab()`.

`URL()` links the value or placeholder. The browser allows relative, HTTP(S), `mailto:` and `tel:` links. Check the destination before linking to user-provided URLs. Don't put essential information only in a tooltip.

<DynamicSetting language="go" methods="Label() HiddenLabel() InlineLabel() Alignment() Tooltip() URL() OpenURLInNewTab()" expressions="browser" />

`Tooltip()` shows only on a value. To show a tooltip on the placeholder, use `EmptyTooltip()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("nickname").
	Placeholder("None").
	EmptyTooltip("Customers can add a nickname from their profile.")
```

<DynamicSetting language="go" methods="EmptyTooltip()" expressions="browser" />

### Running an action when an entry is clicked

Use `Action()` to run a single [action](../actions/overview) when a value is clicked. In a list, each value runs the same action unless it has a `URL()`, which takes precedence:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("status").
	Action(actions.NewAction("changeStatus").
		Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) {
			return "Changed", nil
		})))
```

An entry's actions are keyed by its name, so give entries with the same name different `Key()`s if both have actions.

## Adding a hint to an entry

You may show a hint beside an entry's label using the `Hint()` method. Add an icon with `HintIcon()`, give it a tooltip with `HintIconTooltip()`, change the color of the hint and its icon with `HintColor()`, and add actions with `HintAction()`. Each `HintAction()` call adds another action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("email").
	Hint("Verified").
	HintIcon(filament.HeroiconCheckBadge).
	HintIconTooltip("Verified on sign up").
	HintColor(filament.ColorSuccess).
	HintAction(actions.NewAction("resend"))
```

<DynamicSetting language="go" methods="Hint() HintIcon() HintIconTooltip() HintColor()" expressions="browser" />

## Adding helper text to an entry

You may set the text shown under an entry's value using the `HelperText()` method. Pass an empty string to show none:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("plan").
	HelperText("Renews every month.")
```

<DynamicSetting language="go" methods="HelperText()" expressions="browser" />

## Showing entries alongside fields

Entries don't add form state, so they aren't validated or saved.

### Previewing the form's state

To preview what the user types without a server request, use `FromState(true)` on a schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewForm("edit").
	Subject(filament.NewMapSubject(map[string]any{
		"address": map[string]any{"city": "Bath"},
	})).
	FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"address": map[string]any{"city": "Bath"}}, nil
	}).
	Schema([]filament.Component{
		schemas.NewSection("Address").
			StatePath("address").
			Schema([]filament.Component{
				infolists.NewTextEntry("city").
					Label("Original city"),
				forms.NewTextInput("city"),
				schemas.NewSection("Preview").
					Schema(filament.NewSchema(
						infolists.NewTextEntry("city").
							Default("Unknown"),
					).
						FromState(true)),
			}),
	})
```

The first entry reads the subject and keeps showing “Bath”, while the preview follows the field. A preview reads only declared fields sent to the browser, never the subject, and treats lists and maps as missing.

In callbacks that build the schema or decide visibility, `ResolveState(ctx)` treats a `FromState(true)` lookup as missing, so read the form with `ctx.Get("city")` instead. There, an expression in `State()` or `Default()` can also read server-only fields, so don't send the result to the browser unless the user may see it.

### Calculating state in the browser

[Expressions](../schemas/expressions) in `State()` and `Default()` calculate a preview in the browser without `Live()` or `FromState(true)`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("delivery").
	State(filament.When(filament.State("city").Is("York"), "Local", "")).
	Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard"))
```

Every branch of a browser expression, and any fixed default it uses, reaches the browser, so keep private calculations in callbacks.

### Updating an entry from a live field

`State()` and `Default()` callbacks run only on the server, so the entry updates when a [live field](../forms/live-updates) renders the form again. Here the label follows an expression in the browser, and the summary follows a callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

forms.NewForm("edit").
	Schema([]filament.Component{
		forms.NewTextInput("city").
			LiveOnBlur(true),
		infolists.NewTextEntry("summary").
			State(func(ctx *filament.Context) (any, error) {
				return "City: " + ctx.String("city"), nil
			}).
			Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
	})
```

## Adding extra content to an entry

Each entry slot accepts plain text, a [`filament.HTMLString`](../schemas/primes#rendering-html), a [list of text or components](../schemas/overview#adding-text-to-a-schema), a `*filament.Schema` or a callback returning any of these:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("contact").
	Key("contact").
	State("Ada").
	BelowLabel("Primary contact").
	BelowContent(filament.End("Available on weekdays"))
```

You may [align content](../forms/overview#aligning-extra-content) across the slots above or below the label or value. To empty a slot, use its remover, such as `WithoutBelowLabel()`.

The slots are `AboveLabel()`, `BeforeLabel()`, `AfterLabel()` and `BelowLabel()` around the label, and `AboveContent()`, `BeforeContent()`, `AfterContent()` and `BelowContent()` around the value. Components passed to `Schema()` follow `BelowContent()`. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply, and fields in a slot still belong to the surrounding form.

<DynamicSetting language="go" methods="AboveLabel() BelowLabel() BeforeLabel() AfterLabel() AboveContent() BelowContent() BeforeContent() AfterContent()" expressions="none" />

## Adding extra HTML attributes to an entry

You may pass extra HTML attributes to the element around an entry's value using the `ExtraAttributes()` method. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored. An empty value adds an attribute without a value:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("slug").
	ExtraAttributes(map[string]string{"title": "URL slug"})
```

Calling `ExtraAttributes()` again replaces the previous attributes. Use `MergeExtraAttributes()` to add to them instead.

<DynamicSetting language="go" methods="ExtraAttributes()" expressions="none" />

### Adding extra HTML attributes to the entry wrapper

You may pass extra HTML attributes to the wrapper around the entry's label and content using the `ExtraEntryWrapperAttributes()` method. Use `MergeExtraEntryWrapperAttributes()` to add to earlier attributes:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("slug").
	ExtraEntryWrapperAttributes(map[string]string{"class": "components-locked"})
```

<DynamicSetting language="go" methods="ExtraEntryWrapperAttributes()" expressions="none" />
