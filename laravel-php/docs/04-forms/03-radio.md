---
title: Radio
---

## Introduction

A radio group lets the user choose one option from a list. Pass the values and their labels to `options()`:

```php
use Filament\Forms\Components\Radio;

Radio::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ]);
```

<DynamicSetting language="php" methods="options()" expressions="browser" />

The form submits `null` when nothing is selected. Use `required()` to require a choice.

You may also use [HTML labels](select#using-html-in-option-labels) or an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser). Radio options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), use `SelectOption` instances in a fixed list or callback to submit numbers, booleans or backed enum cases. Before submission, validation rules, callbacks and expressions read the value as text.

Array keys and options from expressions submit strings unless you set an enum with `enum()`.

Choosing **Normal** submits the integer `0`:

```php
use Filament\Forms\Components\Radio;
use Filament\Forms\SelectOption;

Radio::make('priority')
    ->options([
        SelectOption::make(0, 'Normal'),
        SelectOption::make(1, 'High'),
    ]);
```

To select **Normal** by default, use `default(0)`. A default of `false` selects the option with value `'false'`, or `'0'` when using the [`boolean()` shortcut](#setting-boolean-options).

## Setting option descriptions

Use `descriptions()` to show supporting text below each label. Use the same keys as in `options()`:

```php
use Filament\Forms\Components\Radio;

Radio::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->descriptions([
        'draft' => 'Only visible to editors.',
        'scheduled' => 'Visible from the publication date.',
        'published' => 'Visible to everyone.',
    ]);
```

<DynamicSetting language="php" methods="descriptions()" expressions="browser" />

Strings display as plain text. For formatted descriptions, pass an `HtmlString` or another `Htmlable`, just as for [option labels](select#using-html-in-option-labels). Escape user input with `e()` before including it in HTML.

## Using an enum for the options

Pass an [enum](select#using-an-enum-for-the-options) to `options()` to submit the chosen case. Implement `Filament\Contracts\HasLabel` to set the labels and `Filament\Contracts\HasDescription` to supply descriptions with `getDescription(): string | Htmlable | null`:

```php
use App\Enums\Status;
use Filament\Forms\Components\Radio;

Radio::make('status')
    ->options(Status::class);
```

To offer only some cases, pass a list of them to `options()`. Each case keeps its [label and description](../resources/enums#defining-an-enum). Use `descriptions()` to supply your own descriptions instead.

## Displaying options as cards

Use `cards()` to give each option its own selectable card:

```php
use Filament\Forms\Components\Radio;

Radio::make('changes')
    ->options(['mine' => 'Keep my changes', 'saved' => 'Use the saved version'])
    ->cards();
```

<DynamicSetting language="php" methods="cards()" expressions="browser" />

## Positioning the options inline with each other

Use `inline()` to display the options side by side:

```php
use Filament\Forms\Components\Radio;

Radio::make('feedback')
    ->label('Like this post?')
    ->boolean()
    ->inline();
```

<DynamicSetting language="php" methods="inline()" expressions="browser" />

## Arranging options in columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange options in a responsive grid. By default, the options run down each column. Use `gridDirection(GridDirection::Row)` to list them across each row instead:

```php
use Filament\Forms\Components\Radio;
use Filament\GridDirection;

Radio::make('delivery')
    ->options([
        'pickup' => 'Pickup',
        'standard' => 'Standard',
        'express' => 'Express',
        'overnight' => 'Overnight',
    ])
    ->columns(['md' => 2, 'xl' => 4])
    ->gridDirection(GridDirection::Row);
```

<DynamicSetting language="php" methods="gridDirection()" expressions="browser" />

## Disabling specific options

Use `disableOptionWhen()` to disable an option based on its `$value` or plain-text `$label`:

```php
use Filament\Forms\Components\Radio;

Radio::make('status')
    ->options(['draft' => 'Draft', 'published' => 'Published'])
    ->disableOptionWhen(static fn (string $value): bool => $value === 'published');
```

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

Pass `merge: true` to add another condition instead of replacing the previous one. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options. Inside a callback, use `$component->getEnabledOptions($context)` to get their labels keyed by value:

```php
use Filament\Context;
use Filament\Forms\Components\Radio;

Radio::make('delivery')
    ->options(['pickup' => 'Pickup', 'standard' => 'Standard'])
    ->helperText(static fn (Radio $component, Context $context): string => count($component->getEnabledOptions($context)) . ' delivery methods available.');
```

## Setting boolean options

Use `boolean()` for **Yes** and **No** options. The form submits `true`, `false` or `null` if neither option is selected. When reading the field in a callback or expression before submission, use `'1'` for **Yes** and `'0'` for **No**.

```php
use Filament\Forms\Components\Radio;

Radio::make('notify')
    ->boolean();
```

You may customize either label with `trueLabel` or `falseLabel`:

```php
use Filament\Forms\Components\Radio;

Radio::make('notify')
    ->boolean(trueLabel: 'Send a notification', falseLabel: 'Skip notification');
```

## Preventing duplicate choices in a repeater

Use [`disableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`fixIndistinctState()`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live()`.

```php
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        Radio::make('role')
            ->options(['owner' => 'Owner', 'billing' => 'Billing contact'])
            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
    ]);
```

<DynamicSetting language="php" methods="fixIndistinctState()" expressions="none" />
