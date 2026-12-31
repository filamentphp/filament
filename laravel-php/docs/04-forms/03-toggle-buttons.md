---
title: Toggle buttons
---

## Introduction

Toggle buttons let the user choose one option, or several, from a group of buttons. Pass the values and their labels to `options()`:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ]);
```

<DynamicSetting language="php" methods="options()" expressions="browser" />

By default, the field stores one selected option. Pressing that option again clears the field to `null`.

With `required()`, a single choice works like a radio group. Once the user selects an option, they can replace it with another but not clear it, and the arrow keys move between options.

Use [`multiple()`](#selecting-multiple-buttons) to store more than one option. A required multiple choice can still be emptied while editing, but it fails validation on submit.

You may also use [HTML labels](select#using-html-in-option-labels) or an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser). Options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), use `SelectOption` instances in a fixed list or callback to submit numbers, booleans or backed enum cases. Before submission, validation rules, callbacks and expressions read the value as text.

Array keys and options from expressions submit strings unless you set an enum with `enum()`.

Choosing **Normal** submits the integer `0`:

```php
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\SelectOption;

ToggleButtons::make('priority')
    ->options([
        SelectOption::make(0, 'Normal'),
        SelectOption::make(1, 'High'),
    ]);
```

## Using an enum for the options

Pass an [enum](../resources/enums#using-an-enum-for-options) to `options()` to submit the chosen case. Each button uses the case's label, and its color and icon when the enum implements `Filament\Contracts\HasColor` or `Filament\Contracts\HasIcon`:

```php
use App\Enums\Status;
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('status')
    ->options(Status::class);
```

When you build the field [from an attribute](../resources/attributes#building-components-from-attributes), it uses the attribute's options or infers enum choices from the bound subject's type. Settings on the component override them.

## Changing the color of option buttons

Use `colors()` to set the [color](../schemas/primes#coloring-text) of each button. Use the same keys as in `options()`:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->colors([
        'draft' => 'info',
        'scheduled' => 'warning',
        'published' => 'success',
    ]);
```

<DynamicSetting language="php" methods="colors()" expressions="none" />

A selected button uses its color, or `primary` if it has none. Unselected buttons are gray. A nonempty `colors()` map replaces an enum's colors.

## Adding icons to option buttons

Use `icons()` to show an [icon](../../../ui/docs/10-icons.md) in each button. Use the same keys as in `options()`:

```php
use Filament\Forms\Components\ToggleButtons;
use Filament\Heroicon;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->icons([
        'draft' => Heroicon::OutlinedPencil,
        'scheduled' => Heroicon::OutlinedClock,
        'published' => Heroicon::OutlinedCheckCircle,
    ]);
```

<DynamicSetting language="php" methods="icons()" expressions="none" />

A nonempty `icons()` map replaces an enum's icons.

To show only the icons, use `hiddenButtonLabels()`. Screen readers still read each option's label:

```php
use Filament\Forms\Components\ToggleButtons;
use Filament\Heroicon;

ToggleButtons::make('alignment')
    ->options([
        'start' => 'Align start',
        'center' => 'Align center',
        'end' => 'Align end',
    ])
    ->icons([
        'start' => Heroicon::OutlinedBars3BottomLeft,
        'center' => Heroicon::OutlinedBars3,
        'end' => Heroicon::OutlinedBars3BottomRight,
    ])
    ->hiddenButtonLabels();
```

<DynamicSetting language="php" methods="hiddenButtonLabels()" expressions="browser" />

## Adding tooltips to option buttons

Use `tooltips()` to show a tooltip on each button. Use the same keys as in `options()`:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->tooltips([
        'draft' => 'Set as a draft before publishing.',
        'scheduled' => 'Schedule publishing on a specific date.',
        'published' => 'Publish now.',
    ]);
```

<DynamicSetting language="php" methods="tooltips()" expressions="none" />

A [disabled option](#disabling-specific-options) with a tooltip can still be focused, so the user can read why it's unavailable.

## Changing the button size

Use `size()` to change the size of every button. Pass `null` to restore the default `Size::Medium`:

```php
use Filament\Forms\Components\ToggleButtons;
use Filament\Size;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->size(Size::Small);
```

<DynamicSetting language="php" methods="size()" expressions="browser" />

## Setting boolean options

Use `boolean()` for **Yes** and **No** options in green and red, with check and cross icons. The form submits `true`, `false` or `null` if neither option is selected. When reading the field in a callback or expression before submission, use `'1'` for **Yes** and `'0'` for **No**.

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('feedback')
    ->label('Like this post?')
    ->boolean();
```

Call `colors()` or `icons()` after `boolean()` to replace its colors or icons. You may customize either label with `trueLabel` or `falseLabel`:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('feedback')
    ->label('Like this post?')
    ->boolean(trueLabel: 'Absolutely!', falseLabel: 'Not at all!');
```

## Positioning the options inline with each other

Use `inline()` to display the buttons side by side:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('feedback')
    ->label('Like this post?')
    ->boolean()
    ->inline();
```

<DynamicSetting language="php" methods="inline()" expressions="browser" />

## Grouping option buttons

Use `grouped()` to join the buttons into one compact row:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('feedback')
    ->label('Like this post?')
    ->boolean()
    ->grouped();
```

<DynamicSetting language="php" methods="grouped()" expressions="browser" />

## Filling the container's width

By default, each button is only as wide as it needs to be. Use `fullWidth()` to stretch the buttons across the field, whether they're stacked, inline or grouped:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('feedback')
    ->label('Like this post?')
    ->boolean()
    ->inline()
    ->fullWidth();
```

<DynamicSetting language="php" methods="fullWidth()" expressions="browser" />

## Selecting multiple buttons

Use `multiple()` to let the user select several options. The form submits a list of the selected values:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ]);
```

<DynamicSetting language="php" methods="multiple()" expressions="none" />

If you're saving the list with Eloquent, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the model attribute.

## Arranging options in columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange the buttons in a responsive grid. By default, the buttons run down each column. Use `gridDirection(GridDirection::Row)` to list them across each row instead:

```php
use Filament\Forms\Components\ToggleButtons;
use Filament\GridDirection;

ToggleButtons::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->columns(['md' => 2])
    ->gridDirection(GridDirection::Row);
```

<DynamicSetting language="php" methods="gridDirection()" expressions="browser" />

Inline and grouped buttons don't use columns.

## Disabling specific options

Use `disableOptionWhen()` to disable an option based on its `$value` or plain-text `$label`:

```php
use Filament\Forms\Components\ToggleButtons;

ToggleButtons::make('status')
    ->options([
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
    ])
    ->disableOptionWhen(static fn (string $value): bool => $value === 'published');
```

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

Pass `merge: true` to add another condition instead of replacing the previous one. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options, whatever the buttons show. Inside a callback, use `$component->getEnabledOptions($context)` to get their labels keyed by value.

## Preventing duplicate choices in a repeater

Use [`disableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`fixIndistinctState()`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live()`.

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\ToggleButtons;

Repeater::make('members')
    ->schema([
        ToggleButtons::make('role')
            ->options(['owner' => 'Owner', 'billing' => 'Billing contact'])
            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
    ]);
```

<DynamicSetting language="php" methods="fixIndistinctState()" expressions="none" />
