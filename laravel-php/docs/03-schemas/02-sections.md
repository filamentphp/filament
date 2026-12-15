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

Sections use an `h2` heading by default. You may choose `HeadingLevel::H1` through `HeadingLevel::H6` to match the page's document outline:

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

Aside sections don't collapse. Collapsing only hides content. Its fields still fill, validate and submit, so protect sensitive data with authorization instead.

### Persisting collapsed sections in the user's browser

You can remember whether the user collapsed a section in local storage using the `persistCollapsed()` method, so it stays that way when they reload the page. The section needs a `key()`, which identifies it within the panel and page:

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

<DynamicSetting language="php" methods="persistCollapsed()" expressions="browser" />

Inside a repeater, the key includes the item's key, so only persist a choice per item when item keys stay with their records.

## Compact section styling

When nesting sections, you can use a more compact styling:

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

By default, sections have a contrasting background color, which makes them stand out against a gray background. Secondary styling gives the section a less contrasting background, which suits a section nested inside another section:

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

You may insert [actions](../06-actions/01-overview.md) and any other schema component (usually [prime components](03-primes.md)) into the header of a section by passing an array of components to the `afterHeader()` method:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->afterHeader([
        Action::make('test'),
    ])
    ->schema([
        Text::make('Requests are limited per API key.'),
    ]);
```

## Inserting actions and other components in the footer of a section

You may insert actions and any other schema component into the footer of a section by passing an array of components to the `footer()` method:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Rate limiting')
    ->description('Prevent abuse by limiting the number of requests per period')
    ->schema([
        Text::make('Requests are limited per API key.'),
    ])
    ->footer([
        Action::make('test'),
    ]);
```

## Inserting components above and below the section

`aboveContent()` and `belowContent()` insert components above and below the section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Billing')
    ->aboveContent([
        Text::make('Invoices are sent on the first of the month.'),
    ])
    ->schema([
        TextInput::make('billing_email')
            ->email(),
    ])
    ->belowContent([
        Text::make('Prices exclude tax.'),
    ]);
```

## Adding a label above the section

You may add a label above the section with `label()`, and insert components before and after it with `beforeLabel()` and `afterLabel()`, which only appear with a label:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make()
    ->label('Shipping address')
    ->afterLabel([
        Text::make('Optional')
            ->badge(),
    ])
    ->schema([
        TextInput::make('street'),
    ]);
```

<DynamicSetting language="php" methods="label()" expressions="browser" />

Each of these positions accepts an array, a `Schema` or a callback returning either. Calling the method again replaces that position. The position's name adds a level to the keys and state paths of its fields, so a field named `note` in `afterHeader()` has the state path `afterHeader.note`. Give sections distinct keys when they share a parent.

## Using grid columns within a section

You may use the `columns()` method to create a [grid](01-overview.md) within the section:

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
