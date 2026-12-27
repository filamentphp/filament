---
title: Live updates
---

## Introduction

A live field renders the form again when it changes, and runs its hooks:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Illuminate\Support\Str;

TextInput::make('title')
    ->live(onBlur: true)
    ->afterStateUpdated(static function (Set $set, mixed $state): void {
        $set('slug', Str::slug(is_string($state) ? $state : ''));
    });
```

The `slug` field must be in the same form. Callbacks run on the server, so use [expressions](../schemas/expressions) for settings that should change without a request.

## Making a field live

`live()` sends text after a 300 ms pause in typing, and chosen values, such as select options, immediately. Use `live(onBlur: true)` to send text when the field loses focus, or `live(debounce: 750)` to delay text and chosen values by that many milliseconds.

Each call replaces every argument, and `live(false)` turns live updates off.

The `condition`, `onBlur` and `debounce` arguments each accept a [callback](overview#field-callbacks):

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('title')
    ->live(
        condition: static fn (Get $get): bool => $get('mode') !== 'manual',
        onBlur: static fn (Get $get): bool => $get('mode') === 'review',
        debounce: static fn (Get $get): int => $get('speed') === 'slow' ? 750 : 300,
    );
```

<DynamicSetting language="php" methods="live()" expressions="none" />

They run when the server renders the field, not as the user types. A `null` or `0` debounce uses the default delay.

## Running a hook when a field changes

You may run a hook after a field changes using the `afterStateUpdated()` method. If the field isn't live, the hook runs on the next live update, [writing component method](../schemas/custom-components#changing-the-forms-state-from-a-method) or submission.

<DynamicSetting language="php" methods="afterStateUpdated()" expressions="none" />

Calling it again adds another hook, which runs after the earlier ones. To remove all hooks registered so far on the same component, use `clearAfterStateUpdatedHooks()` or `afterStateUpdated(null)`.

Hidden and disabled fields don't run their hooks. The browser can replay a change, so keep hooks free of side effects outside the form.

### Reading the value before the change

You may read the field's value before the change by requesting `$old`, or with `$context->old()`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;

TextInput::make('email')
    ->live(onBlur: true)
    ->afterStateUpdated(static function (Set $set, ?string $old): void {
        $set('previous_email', $old);
    });
```

### Running a hook on a component

Forms, sections, repeaters and custom components accept `afterStateUpdated()` too. Their hooks run once, after the hooks of the fields inside them, innermost first, so a form's hooks run last. Their old value is `null`.

## Rendering only some components again

After a live update, Filament renders the whole form again. You may render only some components using the `partiallyRenderComponentsAfterStateUpdated()` method, passing their [keys](../schemas/overview#setting-component-keys):

```php
use Filament\Forms\Components\TextInput;

TextInput::make('title')
    ->live()
    ->partiallyRenderComponentsAfterStateUpdated(['preview']);
```

Keys are relative to the field's keyed container. Each leading `../` leaves one level, and a leading `/` starts from the form. To render the field itself too, use the `partiallyRenderAfterStateUpdated()` method.

<DynamicSetting language="php" methods="partiallyRenderComponentsAfterStateUpdated() partiallyRenderAfterStateUpdated()" expressions="server" />

If a key no longer exists, Filament renders the whole form.
