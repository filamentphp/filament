---
title: Tags input
---

## Introduction

The tags input lets you enter a list of tags. It submits them as a `[]any` of strings:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags")
```

Users press Enter to add the typed tag, and focus leaving the field adds it too. The browser trims each tag it adds, and ignores blank tags and tags already in the list.

You may fill it with a slice of strings. Numbers become text, and other items are left out.

### Saving to a model

If you save the tags in a model, use a JSON column and declare its field as a slice:

```go
import "go.laravel.com/db"

type Post struct {
	ID   int64              `json:"id"`
	Tags db.JSON[[]string] `json:"tags"`
}
```

## Comma-separated tags

You may store the tags in one separated string instead of a list. Pass the separator to `Separator()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	Separator(",")
```

The field splits a filled string by the separator, leaving out blank tags, and joins the tags after validation.

<DynamicSetting language="go" methods="Separator()" expressions="none" />

## Autocompleting tag suggestions

Pass a slice of suggestions to `Suggestions()` to offer them while the user types. The field doesn't suggest tags already added:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	Suggestions([]string{
		"tailwindcss",
		"react",
		"laravel",
		"inertia",
	})
```

Users can still add tags that aren't suggested.

<DynamicSetting language="go" methods="Suggestions()" expressions="browser" />

## Defining split keys

Enter always adds a tag. Pass other keys to `SplitKeys()` to add one with them too, named as [`KeyboardEvent.key`](https://developer.mozilla.org/en-US/docs/Web/API/KeyboardEvent/key) names them, such as `Tab` or `" "`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	SplitKeys([]string{"Tab", " "})
```

Tab moves focus on as usual when nothing is typed. Pasting text splits it into tags by the single-character split keys, or adds it as one tag when there are none.

<DynamicSetting language="go" methods="SplitKeys()" expressions="browser" />

## Adding a prefix and suffix to individual tags

Use `TagPrefix()` or `TagSuffix()` to show text before or after each tag without changing the field's state:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("percentages").
	TagSuffix("%")
```

<DynamicSetting language="go" methods="TagPrefix() TagSuffix()" expressions="browser" />

## Reordering tags

Use `Reorderable()` to let users drag tags into a new order, or move them with the keyboard: Space picks up the focused tag, the arrow keys move it, then Space drops it or Escape cancels:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	Reorderable(true)
```

Pass `false` to turn reordering off.

<DynamicSetting language="go" methods="Reorderable()" expressions="browser" />

## Changing the color of tags

Pass a [color](../schemas/primes#coloring-text) to `Color()` to change the tags' color. They use `filament.ColorPrimary` by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTagsInput("tags").
	Color(filament.ColorDanger)
```

<DynamicSetting language="go" methods="Color()" expressions="browser" />

## Making the field read-only

Use `ReadOnly()` to show the tags without letting users add, remove or reorder them:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	ReadOnly(true)
```

A read-only field is still focusable and submitted. Use [`Submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

## Trimming whitespace

Use `Trim()` to trim whitespace from the beginning and end of each tag:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTagsInput("tags").
	Trim(true)
```

Filament [strips characters](text-input#stripping-characters), then trims each tag, then validates the result. Tags left blank are removed, and with `Separator()`, cleanup happens before joining. This cleans filled values and other requests the browser didn't send, since the browser already trims what users type. [`ctx.Get()`](overview#changing-a-fields-submitted-value) in the field's `SubmitUsing()` callback reads the tags before cleanup.

<DynamicSetting language="go" methods="Trim()" expressions="none" />

## Customizing the loading placeholder

Pass trusted HTML to `LoadingPlaceholder()` to show it while the tags input loads, in place of its tags and placeholder:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTagsInput("tags").
	LoadingPlaceholder(filament.HTMLString("<span>Loading tags…</span>"))
```

Keep the HTML decorative and noninteractive. Without it, the field shows the tags and placeholder while it loads.

<DynamicSetting language="go" methods="LoadingPlaceholder()" expressions="none" />

## Tags validation

As well as all rules listed in [validating fields](overview#validating-fields), you may validate each tag by passing rules to `NestedRecursiveRules()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTagsInput("tags").
	NestedRecursiveRules([]validation.Rule{
		rule.Min(3),
		rule.Max(255),
	})
```

The field shows the first failing tag's message. Use `NestedRecursiveRule()` to add one rule at a time, and `NestedRecursiveRulesWhen()` to apply rules only while a condition holds. The condition may be a `bool`, a callback, or an expression the server works out from the submitted state:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTagsInput("tags").
	NestedRecursiveRulesWhen([]validation.Rule{rule.Alpha}, filament.State("strict").IsTrue())
```

To replace a tag rule's message, prefix its key with `*.` in [`ValidationMessages()`](validation#validation-messages). Keys without the prefix only replace the field's own messages:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTagsInput("tags").
	NestedRecursiveRules([]validation.Rule{rule.Max(30)}).
	ValidationMessages(map[string]string{
		"*.max": "Keep each tag under 30 characters.",
	})
```
