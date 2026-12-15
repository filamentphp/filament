---
title: Infolists
---

## Introduction

An infolist displays read-only entries in an ordinary [schema](../schemas/overview). You can place entries alongside fields and layout components or use them on their own. You don't need a form or a separate infolist wrapper.

Use a [repeatable entry](repeatable-entry) to display a collection or related records, or to preview an editable repeater.

Use `infolists.NewTextEntry()` to display a labelled value as plain text. For example, show the first contact's name from a map:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema([]filament.Component{
	infolists.NewTextEntry("customer.contacts.0.display_name"),
}).
	Subject(filament.NewMapSubject(map[string]any{
		"customer": map[string]any{"contacts": []any{map[string]any{"display_name": "Ada"}}},
	}))
```

The entry displays “Ada” under “Display name”. Its name is a dot-separated lookup path with zero-based list indices, not a field name or a component key. Use `Key()` separately when you need to [address the entry](../schemas/overview#setting-component-keys).

Dots descend into `map[string]any` and `[]any`. Filament doesn't inspect struct fields or JSON tags, so use a [`State()` callback](#reading-a-subject-and-related-data) to read a struct. Use `0`, `1`, `2` and so on for list indices. A segment such as `01` or `+1` can select a literal map key, but not a list item. Entry names must not contain blank segments or generate a blank label, such as `___`, and invalid names panic when configured.

Authorize access before returning data. Filament sends the resolved value, not the source map or record. Select a string, finite number, boolean or `nil`. Selecting a record, map or list fails rendering.

Filament sends integers outside JavaScript's safe range (±9,007,199,254,740,991) as decimal strings so the browser preserves every digit, including integer `json.Number` values. Callbacks still receive the Go value. When decoding JSON, use `Decoder.UseNumber()` to preserve large identifiers before passing them to `NewMapSubject()`.

With a fixed setting or server callback, `Hidden()` and `Visible()` can withhold the entry's props and children. They do not authorize data access. An expression-hidden entry still reaches the browser, including links and child schemas. Every branch of a browser expression is visible to the user.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

## Sharing a subject and nesting entries

Use `Subject()` on a schema to share a map across its components. Use `StatePath()` on a layout to scope its entries and fields. Set `InlineLabel(true)` on a schema to put labels beside values by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewSchema([]filament.Component{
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
}).
	Subject(filament.NewMapSubject(map[string]any{
		"account": map[string]any{
			"name":     "Acme",
			"contacts": []any{map[string]any{"name": "Ada", "city": "Bath"}},
		},
	})).
	InlineLabel(true)
```

The outer name is “Acme”. The inner name is “Ada” because the paths combine to `account.contacts.0.name`. Callbacks still receive the whole subject. A state path does not change component keys, and binding a subject does not fill fields.

Binding a new subject starts lookups at its root. A schema with its own subject reads from it by default, even inside a [form preview](#showing-entries-alongside-fields). Set `FromState(true)` on that same schema to preview fields instead, in either order. A component's `Subject()` keeps the surrounding preview mode. Use `FromState(false)` on a child schema to read from the subject again.

Named slots add their name to the path and inherit their owner's settings independently of its body schema. A form starts fresh, even inside a section. Configure the form or its schema to bind a subject there.

Use `InlineLabel(false)` on a child schema or individual entry to override an inherited `true`. `WithoutSubject()` clears the subject.

## Setting defaults and placeholders

Use `State()` to override the schema's source for one entry. This sets what the entry displays without writing to the form. If the state is missing, `nil`, empty or only Unicode whitespace, `Default()` supplies the entry's state. A blank default resolves to `nil`. Use `Placeholder()` to display a hint when the state is still `nil`:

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

Even `State(nil)` skips the schema lookup. Zero, `"0"` and `false` keep their values and do not trigger the default or placeholder. Nonblank text keeps its surrounding spaces. `State()` and `Default()` callbacks return `(any, error)`, and Filament calls a default callback only when needed. In presentation callbacks such as `Tooltip()`, `ctx.EntryState()` returns the resolved state, including a default but never a placeholder, with its Go type preserved.

<DynamicSetting language="go" methods="State() Default()" expressions="browser" />

<DynamicSetting language="go" methods="Placeholder() Tooltip()" expressions="browser" />

## Reading a subject and related data

By default, the entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. A missing path gives `nil`, without falling back to a parent subject or form state. Filament looks up names only on `map[string]any` subjects. For request-specific values, bind `NewSubject[map[string]any]()` with a [resolver](../forms/subjects#resolving-and-authorizing-an-existing-record).

For a struct, bind a typed subject and select the value in a `State()` callback. For example, bind the author to a section and one of their posts to a nested entry. Each resolver scopes the lookup to the current user and authorizes the read before returning the record:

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

The post resolver receives the author's context. Once it returns, `ctx.Subject[Post]()` reads the post and `ctx.ParentSubject[Author]()` reads the author. You can also read an authorized relationship in the `State()` callback. Load the relationships you need before rendering to avoid a query per entry.

An ordinary repeater inherits the surrounding subject. Its item keys address form state only. To display a different subject per item, bind it on the item schema, whose resolver can read `ctx.ItemKey()` and `ctx.ItemIndex()`. In a [relationship repeater](../forms/persistence#saving-owned-relationships), each existing item supplies its own related subject. A new item may not have an object yet. Do not use browser-supplied item keys or form values as proof of access.

## Reusing a value in callbacks

Call `ResolveState(ctx)` to calculate an entry's value in the current scope, including its default. For example, hide an unassigned plan and add support instructions for a particular plan:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func planDetails() *filament.Schema {
	plan := infolists.NewTextEntry("plan")

	return filament.NewSchema([]filament.Component{
		plan.
			Visible(func(ctx *filament.Context) (bool, error) {
				state, err := plan.ResolveState(ctx)

				return state != nil, err
			}).
			BelowContent(func(ctx *filament.Context) ([]filament.Component, error) {
				state, err := plan.ResolveState(ctx)
				if err != nil || state != "Enterprise" {
					return nil, err
				}

				return []filament.Component{schemas.NewText("Contact your dedicated support team.")}, nil
			}),
		schemas.NewText("Choose a plan to continue.").
			Visible(func(ctx *filament.Context) (bool, error) {
				state, err := plan.ResolveState(ctx)

				return state == nil, err
			}),
	}).
		Subject(filament.NewMapSubject(map[string]any{"plan": "Enterprise"}))
}
```

This works in visibility, body, slot and sibling callbacks without rendering the entry or creating a field. Each explicit call repeats the calculation in the caller's scope. It does not resolve another component's subject, check its visibility or authorize access. Keep calculations read-only. In presentation callbacks use `ctx.EntryState()` instead to reuse the value already calculated for rendering.

In a repeater's `Deletable()` and `Duplicable()` callbacks, `ResolveState(ctx)` uses the individual item's schema settings both when displaying the controls and when checking a requested operation.

## Presenting the value

Use `Label()` to override the label generated from the last path segment. A blank label restores the generated one. Use `HiddenLabel(true)` to hide it visually while keeping an accessible name. Use `InlineLabel(true)` to place a visible label beside the value:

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

Use `AlignStart()` (the default), `AlignCenter()`, `AlignEnd()`, `AlignLeft()`, `AlignRight()`, `AlignJustify()` or `AlignBetween()`, or pass a `filament.Alignment` constant, such as `filament.AlignmentEnd`, to `Alignment()`. The shortcuts take no argument, so pass a value or callback to `Alignment()` to choose conditionally. Pass `false` to `HiddenLabel()`, `InlineLabel()` or `OpenURLInNewTab()` to undo it. Keep essential information visible rather than relying on a tooltip.

Only the value or placeholder becomes a link. The UI limits links to relative and HTTP(S) URLs. Validate destinations in your application, including which hosts are allowed. Setting a URL, tooltip or placeholder to `""` clears it.

<DynamicSetting language="go" methods="Label() HiddenLabel() InlineLabel() Alignment() Tooltip() URL() OpenURLInNewTab()" expressions="browser" />

Use `EmptyTooltip()` to show a different tooltip while the entry shows its placeholder. Without one, the entry keeps its `Tooltip()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewTextEntry("nickname").
	Placeholder("None").
	EmptyTooltip("Customers can add a nickname from their profile.")
```

<DynamicSetting language="go" methods="EmptyTooltip()" expressions="browser" />

### Running an action when an entry is clicked

Pass an [action](../actions/overview) to `Action()` to run it when the value is clicked. The value becomes the action's button, and a `URL()` takes precedence. Pass `nil` to remove it:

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

An entry without a `Key()` keys its actions by its name, so two entries with the same name need different keys to both have actions.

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

An entry does not create form state, validate, submit or save a value. Use `FromState(true)` on a schema to preview edits without a server request. Here the first entry keeps showing “Bath” while the preview follows the field:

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
					Schema(filament.NewSchema([]filament.Component{
						infolists.NewTextEntry("city").
							Default("Unknown"),
					}).
						FromState(true)),
			}),
	})
```

Both entries read `address.city`. The first reads the subject, and the second reads the current form state. In a repeater, a preview reads the current item. Only declared fields sent to the browser can supply a direct preview value. Undeclared paths, record identifiers carried as repeater metadata, withheld fields, lists and maps count as missing. Filament never falls back to a subject.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `ResolveState(ctx)` treats a direct `FromState(true)` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `ctx.Get("city")`.

If you call `ResolveState(ctx)` in those callbacks, an expression in `State()` or `Default()` can read server-only fields. The same expression on a rendered entry reads those fields as `nil`. Don't pass the callback result to the browser unless the user may see it.

Use [expressions](../schemas/expressions) in `State()` and `Default()` to calculate a preview without `Live()` or `FromState(true)`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("delivery").
	State(filament.When(filament.State("city").Is("York"), "Local", "")).
	Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard"))
```

The browser also follows a default expression when a direct state read is blank or the server supplies a blank value. **Every branch of a browser expression and any fixed default it uses reach the browser**, even when the field already has a value. Keep private calculations in callbacks.

A `Default()` callback keeps the entire value server-side so Filament calls it only when needed. A `State()` callback also runs only on the server. Here the label follows an expression in the browser, while the summary updates when the [live field](../forms/live-updates) triggers a server render:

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

Entries contain many "slots" where you can insert content. Each one accepts a list of components, a schema or a callback returning either:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

infolists.NewTextEntry("contact").
	Key("contact").
	State("Ada").
	BelowLabel([]filament.Component{schemas.NewText("Primary contact")}).
	AfterContent([]filament.Component{schemas.NewText("Available on weekdays")})
```

Use `AboveLabel()`, `BeforeLabel()`, `AfterLabel()` and `BelowLabel()` around the label, or `AboveContent()`, `BeforeContent()`, `AfterContent()` and `BelowContent()` around the value. Components passed to `Schema()` follow the `BelowContent()` slot. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply. Fields you place in a slot still belong to the surrounding form.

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
