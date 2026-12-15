---
title: Prime components
---

## Introduction

Prime components display simple content. Use `Text` for plain, escaped text and `UnorderedList` for a bulleted list of components:

```php
use Filament\Schemas\Components\Text;

Text::make('Choose a page from the navigation to get started.');
```

## Coloring text

You may set a text's semantic color using `color()`:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning`, or `danger`. Pass `null` to restore `gray`. Include meaningful text rather than conveying a status through color alone. If you override the palettes, preserve readable contrast against their backgrounds.

You can also use the `Color` enum for semantic colors and Tailwind CSS 4.1 palettes such as `Color::Indigo`. Use `Color::Gray` to reset to the theme's neutral text.

```php
use Filament\Color;
use Filament\Schemas\Components\Text;

Text::make('Featured')
    ->color(Color::Indigo);
```

<DynamicSetting language="php" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```php
use Filament\Expression;
use Filament\Schemas\Components\Text;

Text::make('Publication status')
    ->color(Expression::when(
        Expression::state('status')->is('published'),
        then: 'success',
        otherwise: 'warning',
    ));
```

### Using custom colors

[Define your custom colors in your stylesheet](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces), then pass a name such as `'navy'` or a case from your own string-backed enum. You don't need to register colors in PHP. Check contrast in both modes, especially when specifying exact colors.

```php
use Filament\Schemas\Components\Text;

enum PlanColor: string
{
    case Enterprise = 'navy';
}

Text::make('Enterprise')
    ->color(PlanColor::Enterprise)
    ->badge();
```

Callbacks and expressions can also return names or enum cases. Expressions use each case's JSON representation. If your enum customizes that representation, pass the backing value instead, such as `PlanColor::Enterprise->value`.

Names must start with a lowercase ASCII letter and contain only lowercase ASCII letters, digits and hyphens. Filament checks the resolved name when rendering, not whether the stylesheet defines it.

## Sizing and weighting text

You may set the font size and weight independently:

```php
use Filament\FontWeight;
use Filament\Schemas\Components\Text;
use Filament\TextSize;

Text::make('Publication summary')
    ->size(TextSize::Large)
    ->weight(FontWeight::SemiBold);
```

Sizes are `TextSize::ExtraSmall`, `Small`, `Medium`, `Large` and `ExtraLarge`. Weights are `FontWeight::Thin`, `ExtraLight`, `Light`, `Normal`, `Medium`, `SemiBold`, `Bold`, `ExtraBold` and `Black`. Pass `null` to restore the theme's defaults: body size and normal weight for text, or caption size and medium weight for badges.

<DynamicSetting language="php" methods="size() weight()" expressions="browser" />

Unsupported color, size or weight values fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

## Changing the font family

Text uses the panel's font by default. You may change it to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono`:

```php
use Filament\FontFamily;
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->fontFamily(FontFamily::Mono);
```

Pass `null` to restore the panel's font.

<DynamicSetting language="php" methods="fontFamily()" expressions="browser" />

## Showing text as a badge

You may present text as a noninteractive badge:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success')
    ->badge();
```

Badges use the theme's badge typography and color palettes unless you override them. They are not buttons or links, receive no keyboard focus and do not announce updates as a live region. Content remains escaped text. Use an interactive component when the user needs to do something.

The `badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="php" methods="badge()" expressions="browser" />

### Adding an icon to the badge

You may add an [icon](../../../ui/docs/10-icons.md) to the badge. It appears before the text by default, and you may move it after the text using `iconPosition()`:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Schemas\Components\Text;

Text::make('Warning')
    ->color('warning')
    ->badge()
    ->icon(Heroicon::ExclamationTriangle)
    ->iconPosition(IconPosition::After);
```

The icon uses the badge's color. Its size defaults to `IconSize::Small`, and you may change it to `IconSize::Medium` or `IconSize::Large` using `iconSize()`. Text that isn't a badge doesn't show the icon.

<DynamicSetting language="php" methods="icon() iconPosition() iconSize()" expressions="browser" />

## Adding a tooltip to the text

You may add a tooltip to the text using `tooltip()`:

```php
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->tooltip('Your secret recovery code');
```

The tooltip appears when the user hovers over or focuses the text. Don't put information only in a tooltip that the user needs to complete a task.

<DynamicSetting language="php" methods="tooltip()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, so clicking it copies the text to the clipboard. Optionally specify a confirmation message and its duration in milliseconds:

```php
use Filament\FontFamily;
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->fontFamily(FontFamily::Mono)
    ->copyable()
    ->copyMessage('Code copied')
    ->copyMessageDuration(1500);
```

The message defaults to “Copied” and shows for 2000 milliseconds, and is announced to assistive technology. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="browser" />

<DynamicSetting language="php" methods="copyMessageDuration()" expressions="none" />

## Showing an unordered list

Use `UnorderedList` to show one bullet for each visible component in its `schema()`. You may pass the items to `make()`, where each string becomes a [`Text`](#introduction) component:

```php
use Filament\Schemas\Components\UnorderedList;

UnorderedList::make([
    'Tables',
    'Schemas',
    'Actions',
    'Notifications',
]);
```

Use `Text` components as items to format each one. A section or a custom component with its own children still counts as one item:

```php
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\TextSize;

UnorderedList::make([
    Text::make('Daily backups'),
    Text::make('Priority support')
        ->size(TextSize::Large),
])
    ->size(TextSize::Large);
```

The list's `size()` controls the bullets independently of each item's [text size](#sizing-and-weighting-text). It accepts the same sizes and defaults to the theme's body size. Pass `null` to restore the default.

<DynamicSetting language="php" methods="size()" expressions="browser" />

To change the items with the request, pass a [callback to `make()` or `schema()`](01-overview.md#working-out-components-from-the-forms-state). Give each item a stable [key](01-overview.md#setting-component-keys), such as `key('backups')`, so it keeps its identity when items move. The list shares the surrounding context and adds no form state or persistence of its own.

Put fields in `schema()`. The built-in list renderer doesn't display named slots, but the form can still validate and submit fields in them.

Filament omits the list if its schema is empty or you hide every item. To avoid empty list items, use [`hidden()`](01-overview.md#hiding-components) on custom components instead of hiding their content in React.

Only include data the user may see. Give custom content meaningful text and accessible names for any controls.

<DynamicSetting language="php" methods="schema()" expressions="none" />
