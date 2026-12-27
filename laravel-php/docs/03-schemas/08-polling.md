---
title: Polling
---

## Introduction

Use `poll()` to refresh read-only data at an interval. Give the component a [key](overview#setting-component-keys) and choose an interval in milliseconds, seconds or minutes:

```php
use Filament\Schemas\Components\Text;

Text::make(static fn (): string => now()->format('H:i:s'))
    ->key('updatedTime')
    ->poll('10s');
```

Polling is off by default. Supported intervals range from `1ms` to `2147483647ms`. Choose an interval that suits the cost of reading the data.

Each refresh runs the page's middleware and resolves the component again. Authorize any records or service data in the same callbacks you use for the initial render.

<DynamicSetting language="php" methods="poll()" expressions="none" />

Return `null` from the interval callback to stop polling while keeping the current content. Use `poll(null)` to remove a polling setting.

## Refreshing data inside a form

You may poll a read-only component inside an ordinary form. Its callbacks receive the current form values without running field update hooks, submitting or saving the form:

```php
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Text;

Form::make('preview')
    ->schema([
        TextInput::make('title'),
        Text::make(static fn (Context $context): string => 'Preview: ' . $context->getString('title'))
            ->key('titlePreview')
            ->poll('1s'),
    ]);
```

The refreshed component and its descendants must be read-only, without fields, forms, actions, uploads, modal definitions or writing methods. Other components keep their input and state. Forms that use `submitDirectly()` do not support component methods or polling.

For a repeatable display collection, poll the collection rather than an individual display item.

Polling does not reload saved form values or protect conflicting saves. It needs no subject, broadcasting service or signed-in user beyond the page's own access requirements.

## Pausing and recovering

Polling pauses while the browser is offline, the tab is hidden or containing content is hidden. It resumes when the content is visible again. A refresh waits for the previous refresh to finish before scheduling the next interval, and ignores responses for replaced components or older form values.

Components due together share a request within their page, form or mounted modal. Each target keeps its own result and access checks. A [lazy-loaded component](overview#lazy-loading-a-read-only-component) starts polling after it loads and sends each refresh separately.

The browser runs up to four lazy loads or subsequent polls at once. Additional requests wait for an available slot.

A temporary failure keeps the previous content and retries at the next interval. An access refusal removes the old content and stops polling. Removing the component stops its timer and cancels its pending request.

Use [real-time updates](realtime) when committed changes should trigger a refresh. You may combine `poll()` and `realtime()` on the same component; they share its refresh queue.
