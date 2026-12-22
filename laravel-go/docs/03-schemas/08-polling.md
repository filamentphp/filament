---
title: Polling
---

## Introduction

Use `Poll()` to refresh read-only data at an interval. Give the component a [key](overview#setting-component-keys) and choose a duration:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/date"
)

schemas.NewText(func(ctx *filament.Context) (string, error) {
	return date.Now(ctx).Format("15:04:05"), nil
}).
	Key("updatedTime").
	Poll(10 * time.Second)
```

Polling is off by default. Pass a `time.Duration` in whole milliseconds, from `time.Millisecond` through `2147483647 * time.Millisecond`. Choose an interval that suits the cost of reading the data.

Each refresh runs the page's middleware and resolves the component again. Authorize any records or service data in the same callbacks you use for the initial render.

<DynamicSetting language="go" methods="Poll()" expressions="none" />

A callback may return `(time.Duration, error)`. Use `WithoutPolling()` to remove an interval or callback. A later `Poll()` call replaces the previous setting.

To stop polling from a callback while keeping the current content, return `(*time.Duration, error)` and use `nil` for the interval:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewText("Revenue").
	Key("total").
	Poll(func(ctx *filament.Context) (*time.Duration, error) {
		if ctx.String("period") == "archived" {
			return nil, nil
		}

		interval := 10 * time.Second

		return &interval, nil
	})
```

Polling stays stopped until another render enables it.

## Refreshing data inside a form

You may poll a read-only component inside an ordinary form. Its callbacks receive the current form values without running field update hooks, submitting or saving the form:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewForm("preview").
	Schema([]filament.Component{
		forms.NewTextInput("title"),
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			return "Preview: " + ctx.String("title"), nil
		}).
			Key("titlePreview").
			Poll(time.Second),
	})
```

The refreshed component and its descendants must be read-only, without fields, forms, actions, uploads, modal definitions or writing methods. Other components keep their input and state. Forms that use `SubmitDirectly(true)` do not support component methods or polling.

For a repeatable display collection, poll the collection rather than an individual display item.

Polling does not reload saved form values or protect conflicting saves. It needs no subject, broadcasting service or signed-in user beyond the page's own access requirements.

## Pausing and recovering

Polling pauses while the browser is offline, the tab is hidden or containing content is hidden. It resumes when the content is visible again. A refresh waits for the previous refresh to finish before scheduling the next interval, and ignores responses for replaced components or older form values.

Components due together share a request within their page, form or mounted modal. Each target keeps its own result and access checks. A [lazy-loaded component](overview#lazy-loading-a-read-only-component) starts polling after it loads and sends each refresh separately.

The browser runs up to four lazy loads or subsequent polls at once. Additional requests wait for an available slot.

A temporary failure keeps the previous content and retries at the next interval. An access refusal removes the old content and stops polling. Removing the component stops its timer and cancels its pending request.

Use [real-time updates](realtime) when committed changes should trigger a refresh. You may combine `Poll()` and `Realtime(true)` on the same component; they share its refresh queue.
