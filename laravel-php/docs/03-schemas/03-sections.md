---
title: Sections
---

## Introduction

You may want to separate your fields into sections, each with a heading and description. To do this, you can use a section component:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->schema([
        TextInput::make('requests_per_minute')
            ->numeric(),
    ]);
```

<DynamicSetting language="php" methods="make() heading() description()" expressions="browser" />

You can also use a section without a header, which just wraps the components in a simple card:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make()
    ->schema([
        TextInput::make('site_name'),
    ]);
```

## Adding an icon to the section's header

You may add an icon to the section's header using the `icon()` method. `iconColor()` changes its color, and `iconSize()` accepts `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```php
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Cart')
    ->description('The items you have selected for purchase')
    ->icon(Heroicon::ShoppingBag)
    ->iconColor('primary')
    ->iconSize(IconSize::Medium)
    ->schema([
        Text::make('Your cart is empty.'),
    ]);
```

<DynamicSetting language="php" methods="icon() iconColor() iconSize()" expressions="browser" />

## Setting the heading level

The section inherits the [schema's heading level](layouts#setting-the-starting-heading-level). You may override it using `headingLevel()`, from `HeadingLevel::H1` to `HeadingLevel::H6`:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\HeadingLevel;

Section::make('Billing')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="headingLevel()" expressions="browser" />

## Positioning the heading and description aside

You may use `aside()` to align the heading and description on the left, and the components inside a card on the right. They stack when the section is narrower than `64rem`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->aside()
    ->schema([
        TextInput::make('requests_per_minute')
            ->numeric(),
    ]);
```

<DynamicSetting language="php" methods="aside()" expressions="browser" />

### Positioning the content before the heading

Use `contentBefore()` with `aside()` to position the content before the heading and description on wide sections:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Rate limiting')
    ->aside()
    ->contentBefore()
    ->schema([
        TextInput::make('requests_per_minute')
            ->numeric(),
    ]);
```

<DynamicSetting language="php" methods="contentBefore()" expressions="browser" />

## Collapsing sections

Sections may be `collapsible()` to optionally hide long content:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Cart')
    ->description('The items you have selected for purchase')
    ->schema([
        TextInput::make('coupon_code'),
    ])
    ->collapsible();
```

Your sections may be `collapsed()` by default, which also makes them collapsible unless you set `collapsible()` yourself:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Cart')
    ->description('The items you have selected for purchase')
    ->schema([
        TextInput::make('coupon_code'),
    ])
    ->collapsed();
```

<DynamicSetting language="php" methods="collapsible() collapsed()" expressions="browser" />

Aside sections don't collapse. A collapsed section's fields still fill, validate and submit, so collapsing doesn't protect sensitive data.

### Persisting collapsed sections in the user's browser

You may remember whether the user collapsed a section in local storage using `persistCollapsed()`, so it stays that way when they reload the page. The choice is stored under the section's [key](#setting-a-sections-key):

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Cart')
    ->schema([
        TextInput::make('coupon_code'),
    ])
    ->collapsible()
    ->persistCollapsed();
```

<DynamicSetting language="php" methods="persistCollapsed()" expressions="browser" />

Inside a repeater, the key includes the item's key, so only persist a choice per item when item keys stay with their records.

## Compact section styling

When nesting sections, you may use `compact()` for a more compact styling:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->schema([
        TextInput::make('requests_per_minute')
            ->numeric(),
    ])
    ->compact();
```

<DynamicSetting language="php" methods="compact()" expressions="browser" />

## Secondary section styling

You may use `secondary()` to give a section a less contrasting background, which suits a section nested inside another section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Notes')
    ->schema([
        TextInput::make('notes'),
    ])
    ->secondary()
    ->compact();
```

<DynamicSetting language="php" methods="secondary()" expressions="browser" />

## Removing the section's container

You may remove the section's card using `contained(false)`. Use `divided()` to draw a line between the components inside the section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Contact details')
    ->contained(false)
    ->divided()
    ->schema([
        TextInput::make('email')
            ->email(),
        TextInput::make('phone')
            ->tel(),
    ]);
```

<DynamicSetting language="php" methods="contained() divided()" expressions="browser" />

## Inserting actions and other components in the header of a section

You may insert [actions](../actions/overview) and any other schema component (usually [prime components](primes)) into the header of a section by passing them to the `afterHeader()` method:

```php
use Filament\Actions\Action;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->afterHeader(Schema::between([
        '60 requests per minute',
        Action::make('test'),
    ]))
    ->schema([
        Text::make('Requests are limited per API key.'),
    ]);
```

You may [align](../forms/overview#aligning-extra-content) actions, [action groups](../actions/grouping-actions) and other components independently in the header and footer.

## Inserting actions and other components in the footer of a section

You may insert actions and any other schema component into the footer of a section by passing them to the `footer()` method:

```php
use Filament\Actions\Action;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->schema([
        Text::make('Requests are limited per API key.'),
    ])
    ->footer(Schema::end(Action::make('test')));
```

## Inserting components above and below the section

`aboveContent()` and `belowContent()` insert components above and below the section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->aboveContent('Invoices are sent on the first of the month.')
    ->schema([
        TextInput::make('billing_email')
            ->email(),
    ])
    ->belowContent('Prices exclude tax.');
```

## Adding a label above the section

You may add a label above the section with `label()`, and insert components before and after it with `beforeLabel()` and `afterLabel()`, which only appear with a label:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make()
    ->label('Shipping address')
    ->afterLabel(
        Text::make('Optional')
            ->badge(),
    )
    ->schema([
        TextInput::make('street'),
    ]);
```

<DynamicSetting language="php" methods="label()" expressions="browser" />

When the label is missing or blank, Filament hides both label slots. Fields in these slots skip validation and submission unless you opt in with `submittedWhenHidden()`.

Each of these six positions accepts plain text, a component, an array of either, a `Schema` or a callback returning any of these. Pass `null` to remove the content.

The position's name adds a level to the keys and state paths of its fields, so a field named `note` in `afterHeader()` has the state path `afterHeader.note`. A section with content in any of these positions uses its [key](#setting-a-sections-key) for them.

## Setting a section's key

When a section needs a key, Filament derives it from the fixed heading and state path. For example, `Section::make('Rate limiting')->persistCollapsed()` uses `rate-limiting::section`, or `rate-limiting::settings::section` with `statePath('settings')`.

You may set the key yourself with `key()`. Do this when the heading is a callback or an expression, when sections with the same heading share a parent, or to keep the same key if the heading changes:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Cart')
    ->key('cart')
    ->schema([
        TextInput::make('coupon_code'),
    ])
    ->collapsible()
    ->persistCollapsed();
```

## Using grid columns within a section

You may use the `columns()` method to create a [grid](layouts#grid-system) within the section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Address')
    ->schema([
        TextInput::make('city'),
        TextInput::make('postcode'),
    ])
    ->columns(2);
```
