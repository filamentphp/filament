---
title: Live updates
---

## Introduction

Make a field live to rerender the form's server callbacks and run pending hooks when it changes:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Illuminate\Support\Str;

TextInput::make('title')
    ->liveOnBlur()
    ->afterStateUpdated(static function (Set $set, mixed $value): void {
        $set('slug', Str::slug(is_string($value) ? $value : ''));
    });
```

The sibling `slug` field must be in the same form. Changes from hooks return to the existing React form without a page visit. Callbacks run on the server; use [expressions](../03-schemas/02-expressions.md) for settings that should also change locally without a request.

## Making a field live

`live()` enables live updates; text waits for a 300 ms typing pause by default. `liveOnBlur()` waits until the field loses focus. `liveDebounce(750)` chooses a typing pause in milliseconds. The shortcuts combine; a later `live(false)` disables them.

You may pass a `Live` instance to `live()`, or a callback returning one or `null`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Live;

TextInput::make('title')
    ->live(new Live(onBlur: true, debounce: 750));
```

<DynamicSetting language="php" methods="live()" expressions="none" />

`live()` also accepts its fixed boolean or `Live` configuration. The blur and debounce shortcuts take fixed configuration only.

## Running a hook when a field changes

`afterStateUpdated()` runs for pending changes in their last-change order, before live rendering or submission. Non-live fields defer hooks until another live change or submission sends them. The browser supplies the changes and prior values; neither establishes authorization. Keep hooks free of external side effects because a browser can replay them.

<DynamicSetting language="php" methods="afterStateUpdated()" expressions="none" />

Request `$old`, or use `$context->old()`, for the previous value; `null` means none was supplied. Filled old values convert as the field's fill does. Hooks run on shared state, so later hooks see earlier changes. Hidden and disabled fields' hooks do not run. One request permits at most 100 changed fields with their own or an ancestor's hook, checked before any hook runs. See [callback injection](01-overview.md#field-callbacks) for typed utilities and other available arguments.

### Running a hook on a component

Sections and custom components accept `afterStateUpdated()` too. Their hooks run after the changed fields' hooks, once per component, innermost first. A container hook's old value is `null`. Dynamic schemas resolve again as hooks change state, and newly appearing fields get defaults.

## Rendering only some components again

`rendersOnly(['preview'])` rerenders only the keyed components named. `rendersOnlyItself()` rerenders the field, and combines with `rendersOnly()`. Both are evaluated after hooks. Relative keys start at the field's keyed container, each leading `../` leaves one keyed level and `/` starts from the form. These are component keys, not state paths.

<DynamicSetting language="php" methods="rendersOnly() rendersOnlyItself()" expressions="server" />

When several fields change, their requested targets combine. If any requests a full render, or a target no longer exists, the whole form renders. Other components' props are not evaluated for a partial render.

## Resolving child schemas

A form's schema stays fixed, but a section or custom component inside it accepts a `schema()` callback. The callback reads state relative to that component's container, and returned fields nest under its `statePath()`. A field removed from the active branch leaves validation and submission; a new field starts with its default. Do not use browser-selected branches as an authorization policy.
