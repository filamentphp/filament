---
title: Polling
---

## Introduction

Use `poll()` to refresh read-only data at an interval. Give the component a [key](overview#setting-component-keys) and choose a duration:

```rust
use std::time::Duration;

use filament::schemas::Text;

Text::new(|_| async { Ok(laravel::now().strftime("%H:%M:%S").to_string()) })
    .key("updatedTime")
    .poll(Duration::from_secs(10))
```

Polling is off by default. Supported intervals range from 1 to 2147483647 whole milliseconds. Choose an interval that suits the cost of reading the data.

Each refresh runs the page's middleware and resolves the component again. Authorize any records or service data in the same callbacks you use for the initial render.

<DynamicSetting language="rust" methods="poll()" expressions="none" />

Return `Some(duration)` from an interval callback to poll, or `None` to stop polling while keeping the current content. Use `without_polling()` to remove a polling setting, including a callback:

```rust
use std::time::Duration;

use filament::schemas::Text;
use filament::Context;

Text::new("Revenue")
    .key("total")
    .poll(|context: Context| async move {
        Ok(if context.get_string("period").as_deref() == Some("archived") {
            None
        } else {
            Some(Duration::from_secs(10))
        })
    })
```

## Refreshing data inside a form

You may poll a read-only component inside an ordinary form. Its callbacks receive the current form values without running field update hooks, submitting or saving the form:

```rust
use std::time::Duration;

use filament::forms::{Form, TextInput};
use filament::schemas::Text;
use filament::Context;

Form::new("preview")
    .schema((
        TextInput::new("title"),
        Text::new(|context: Context| async move {
            Ok(format!("Preview: {}", context.get_string("title").unwrap_or_default()))
        })
            .key("titlePreview")
            .poll(Duration::from_secs(1)),
    ))
```

The refreshed component and its descendants must be read-only, without fields, forms, actions, uploads, modal definitions or writing methods. Other components keep their input and state. Forms that use `submit_directly()` do not support component methods or polling.

For a repeatable display collection, poll the collection rather than an individual display item.

Polling does not reload saved form values or protect conflicting saves. It needs no subject, broadcasting service or signed-in user beyond the page's own access requirements.

## Pausing and recovering

Polling pauses while the browser is offline, the tab is hidden or containing content is hidden. It resumes when the content is visible again. A refresh waits for the previous refresh to finish before scheduling the next interval, and ignores responses for replaced components or older form values.

Components due together share a request within their page, form or mounted modal. Each target keeps its own result and access checks. A [lazy-loaded component](overview#lazy-loading-a-read-only-component) starts polling after it loads and sends each refresh separately.

The browser runs up to four lazy loads or subsequent polls at once. Additional requests wait for an available slot.

A temporary failure keeps the previous content and retries at the next interval. An access refusal removes the old content and stops polling. Removing the component stops its timer and cancels its pending request.

With Laravel Rust 0.4, failed targets in a batch use the configured error status mappings without running custom `render()` or `respond()` callbacks. Return an explicit access-denial status or configure its error status mapping so the refusal removes the old content.

Use [real-time updates](realtime) when committed changes should trigger a refresh. You may combine `poll()` and `realtime()` on the same component; they share its refresh queue.
