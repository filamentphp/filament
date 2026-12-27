---
title: Prime components
---

## Introduction

Prime components display simple content. Use `Text` for plain, escaped text, [`Icon`](#showing-an-icon) for a standalone icon and [`UnorderedList`](#showing-an-unordered-list) for a bulleted list of components:

```php
use Filament\Schemas\Components\Text;

Text::make('Choose a page from the navigation to get started.');
```

You may change the text's content using `content()`, or clear it with `content(null)`.

<DynamicSetting language="php" methods="content()" expressions="browser" />

## Showing an image

Use `Image` to display a URL without binding it to a record value. Provide meaningful alt text for an informative image:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/office.jpg', 'The reception desk at our London office');
```

Only provide URLs the current user may access; hiding an image or knowing its URL never grants permission to read a private file, so its serving endpoint must enforce authorization. The browser accepts relative, HTTP(S), `blob:` and `data:image/` URLs, and does not render other URL schemes.

Pass an empty alt string for a purely decorative image. Decorative images have no accessible name or tooltip and do not enter the keyboard tab order:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/pattern.png', '');
```

You may replace the URL and alt text using `url()` and `alt()`.

<DynamicSetting language="php" methods="url() alt()" expressions="browser" />

### Sizing an image

Images default to a height of `8rem` and automatic width. Set dimensions in integer pixels or CSS lengths; `imageSize()` sets both dimensions, and `imageWidth(null)` or `imageHeight(null)` restores the respective default:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/office.jpg', 'Our London office')
    ->imageWidth(320)
    ->imageHeight('auto');
```

The image keeps its natural proportions inside its box. Set the height to `auto` when the width should determine its proportional height.

<DynamicSetting language="php" methods="imageWidth() imageHeight() imageSize()" expressions="browser" />

### Aligning an image

Images align to the start by default. Use `alignCenter()`, `alignEnd()`, `alignStart()`, `alignLeft()` or `alignRight()`, or pass an `Alignment` to `alignment()`:

```php
use Filament\Alignment;
use Filament\Schemas\Components\Image;

Image::make('/images/office.jpg', 'Our London office')
    ->alignment(Alignment::Center);
```

Images follow the text direction: left aligns like start, and right like end.

Each alignment shortcut accepts a boolean or callback condition; a false condition restores start alignment.

<DynamicSetting language="php" methods="alignment()" expressions="browser" />

### Adding a tooltip to an image

Use `tooltip()` for additional information on hover and keyboard focus. The tooltip describes the image without replacing its alt text; an identical tooltip is omitted to avoid repeating its name. `tooltip(null)` clears it:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/office.jpg', 'Our London office')
    ->tooltip('Open Monday to Friday');
```

<DynamicSetting language="php" methods="tooltip()" expressions="browser" />

### Displaying an avatar

Use `circular()` with equal dimensions for a circular avatar. Circular images crop to fill their box; `circular(false)` restores the ordinary image:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/ada.jpg', 'Ada Lovelace')
    ->imageSize(64)
    ->circular();
```

<DynamicSetting language="php" methods="circular()" expressions="browser" />

### Adding image attributes

Use `extraAttributes()` for classes and safe HTML attributes, including `srcset` and `sizes` for responsive images. Image settings control the source, dimensions and accessible name; event handlers and attributes that override those settings are ignored:

```php
use Filament\Schemas\Components\Image;

Image::make('/images/office.jpg', 'Our London office')
    ->extraAttributes(['loading' => 'lazy', 'data-office' => 'london']);
```

Custom components may send the same [`ImageProps`](../../../ui/docs/03-custom-components.md) and use the exported React `Image` component.

## Rendering HTML

Pass an `HtmlString` to `make()` or `content()` to include links and emphasis:

```php
use Filament\Schemas\Components\Text;
use Illuminate\Support\HtmlString;

Text::make(new HtmlString('<strong>Warning:</strong> Read the <a href="/terms">terms</a>.'));
```

The browser sanitizes every `Htmlable`, including `HtmlString`. It keeps `strong`, `b`, `em`, `i`, `br`, `code` and `a` with an HTTP, HTTPS or relative `href`. Only `href` on links survives. Badges and copy buttons keep link text without making it interactive.

Only send content the user may see. Escape interpolated values and check link destinations before including them in HTML:

```php
use Filament\Context;
use Filament\Schemas\Components\Text;
use Illuminate\Support\HtmlString;

Text::make(static fn (Context $context): HtmlString => new HtmlString(
    'Billing contact: <strong>' . e($context->getString('name')) . '</strong>',
));
```

Expressions return plain strings. For copying, Filament strips tags, skips scripts, styles, templates, `noscript`, SVG and MathML, decodes entities and collapses whitespace, including line breaks, to spaces.

For [custom components](../../../ui/docs/03-custom-components.md#rendering-formatted-content), pass the value through `Filament\Html::content()` in `getProps()`.

### Rendering Markdown

You may convert inline Markdown to an `HtmlString` using Laravel's `str()` helper:

```php
use Filament\Schemas\Components\Text;

Text::make(str('**Warning:** Read the [terms](/terms).')->inlineMarkdown()->toHtmlString());
```

## Coloring text

You may set a text's semantic color using `color()`:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning` or `danger`. Don't convey a status through color alone.

You may also pass a `Color` case, including Tailwind CSS 4.1 palettes such as `Color::Indigo`:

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

[Define a color in your stylesheet](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces), then pass its name, such as `'navy'`, or a case from your own string-backed enum:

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

Callbacks and expressions may return names or enum cases too. If your enum customizes its JSON representation, pass the backing value in expressions instead, such as `PlanColor::Enterprise->value`.

A name must start with a lowercase letter and contain only lowercase letters, digits and hyphens. Filament doesn't check that your stylesheet defines it, so check its contrast in light and dark mode.

## Showing text as a badge

You may show text as a badge using `badge()`:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success')
    ->badge();
```

A badge isn't interactive and doesn't announce changes to screen readers.

<DynamicSetting language="php" methods="badge()" expressions="browser" />

### Adding an icon to the badge

You may add an [icon](../../../ui/docs/10-icons.md) to the badge using `icon()`, and move it after the text using `iconPosition()`:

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

The icon is `IconSize::Small` by default, and you may change it to `IconSize::Medium` or `IconSize::Large` using `iconSize()`. Text that isn't a badge doesn't show the icon.

<DynamicSetting language="php" methods="icon() iconPosition() iconSize()" expressions="browser" />

## Sizing and weighting text

You may set the font size and weight using `size()` and `weight()`:

```php
use Filament\FontWeight;
use Filament\Schemas\Components\Text;
use Filament\TextSize;

Text::make('Publication summary')
    ->size(TextSize::Large)
    ->weight(FontWeight::SemiBold);
```

Sizes are `TextSize::ExtraSmall`, `Small`, `Medium`, `Large` and `ExtraLarge`. Weights are `FontWeight::Thin`, `ExtraLight`, `Light`, `Normal`, `Medium`, `SemiBold`, `Bold`, `ExtraBold` and `Black`. Text uses the theme's body size and normal weight by default, and badges use its caption size and medium weight.

<DynamicSetting language="php" methods="size() weight()" expressions="browser" />

## Changing the font family

You may change the font family to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono` using `fontFamily()`. Text uses the panel's font by default:

```php
use Filament\FontFamily;
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->fontFamily(FontFamily::Mono);
```

<DynamicSetting language="php" methods="fontFamily()" expressions="browser" />

## Adding a tooltip to the text

You may add a tooltip to the text using `tooltip()`:

```php
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->tooltip('Your secret recovery code');
```

Don't put information the user needs only in a tooltip.

<DynamicSetting language="php" methods="tooltip()" expressions="browser" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copyMessage()`:

```php
use Filament\FontFamily;
use Filament\Schemas\Components\Text;

Text::make('28o.-AK%D~xh*.:[4"3)zPiC')
    ->fontFamily(FontFamily::Mono)
    ->copyable()
    ->copyMessage('Code copied');
```

Copying needs a secure (HTTPS) connection.

<DynamicSetting language="php" methods="copyable() copyMessage()" expressions="browser" />

## Showing an icon

Pass a `Heroicon` or a registered [icon name or alias](../../../ui/docs/10-icons.md) to `Icon::make()`. The icon doesn't trigger an action or submit a form value:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Icon;

Icon::make(Heroicon::Star);
```

You may replace the icon using `icon()`. An empty name hides it.

<DynamicSetting language="php" methods="make() icon()" expressions="browser" />

### Providing an accessible label

Screen readers ignore decorative icons. If the icon conveys information that isn't available as text, use `aria-label` to name it or `aria-labelledby` to reference existing text:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Icon;

Icon::make(Heroicon::CheckCircle)
    ->extraAttributes(['aria-label' => 'Verified']);
```

### Setting the icon color

Icons use `primary` by default. You may set any of the same [colors as text](#coloring-text), including [custom colors](#using-custom-colors):

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Icon;

Icon::make(Heroicon::ExclamationCircle)
    ->color('danger');
```

<DynamicSetting language="php" methods="color()" expressions="browser" />

### Setting the icon size

Icons use `IconSize::Medium` by default. You may set the size to `IconSize::ExtraSmall`, `Small`, `Large`, `ExtraLarge` or `TwoExtraLarge`:

```php
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Schemas\Components\Icon;

Icon::make(Heroicon::Star)
    ->size(IconSize::Large);
```

<DynamicSetting language="php" methods="size()" expressions="browser" />

### Adding a tooltip to the icon

`tooltip()` shows plain text on hover and keyboard focus. It also names the icon for screen readers unless you provide an accessible label:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Icon;

Icon::make(Heroicon::Clock)
    ->tooltip('Awaiting review');
```

<DynamicSetting language="php" methods="tooltip()" expressions="browser" />

## Showing an unordered list

You may show a bulleted list using `UnorderedList::make()`. Each string becomes a [`Text`](#introduction) component:

```php
use Filament\Schemas\Components\UnorderedList;

UnorderedList::make([
    'Tables',
    'Schemas',
    'Actions',
    'Notifications',
]);
```

You may pass `Text` components to format each item. Any other component, such as a section, is also one item:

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

The list's `size()` sets the bullets' size, separately from each item's [text size](#sizing-and-weighting-text).

<DynamicSetting language="php" methods="size()" expressions="browser" />

You may pass a [callback](overview#working-out-components-from-the-forms-state) to work out the items. Give each item a stable [key](overview#setting-component-keys), such as `key('backups')`, so it keeps its identity when items move.

Fields may be items too. The list doesn't display named slots, but fields inside them still validate and submit.

The list isn't shown when every item is hidden. To hide a custom component's item, use [`hidden()`](overview#hiding-components) rather than rendering nothing in React. Only include data the user may see.

<DynamicSetting language="php" methods="make()" expressions="none" />
