---
title: Color picker
---

## Introduction

The color picker lets users pick a color visually or type its value. By default, it stores the color in HEX format:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('color');
```

Users can pick a color in a panel or type any value, which stays as they typed it until [validation](#color-picker-validation) checks it. An empty field submits `null`.

## Setting the color format

While HEX format is used by default, you can choose which color format to use:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('hsl_color')
    ->hsl();

ColorPicker::make('rgb_color')
    ->rgb();

ColorPicker::make('rgba_color')
    ->rgba();
```

Colors picked in the panel are written in this format, such as `hsl(210, 80%, 50%)` or `rgba(59, 130, 246, 0.5)`. Only RGBA includes transparency, with an opacity slider in the panel.

<DynamicSetting language="php" methods="format()" expressions="none" />

## Offering preset colors

You may list colors below the picker, such as your brand's palette, using the `presetColors()` method. Clicking a preset color selects it:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('color')
    ->presetColors([
        '#ef4444' => 'Red',
        '#f59e0b' => 'Amber',
        '#3b82f6' => 'Blue',
        '#111827',
    ]);
```

<DynamicSetting language="php" methods="presetColors()" expressions="none" />

Each key is a color and its value is the label that screen readers announce and that is shown when hovering over it. A color without a key is used as its own label.

Preset colors are saved exactly as they are written, so write them in the [format of the color picker](#setting-the-color-format). The preset color that matches the current state is highlighted.

## Picking a color from the screen

You may add a button to pick a color from anywhere on the screen using the `eyeDropper()` method:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('color')
    ->eyeDropper();
```

<DynamicSetting language="php" methods="eyeDropper()" expressions="browser" />

The picked color is converted to the [format of the color picker](#setting-the-color-format). The button uses the browser's [EyeDropper API](https://developer.mozilla.org/en-US/docs/Web/API/EyeDropper_API), and is hidden in browsers that do not support it.

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Allowing the color to be copied to the clipboard

Use `copyable()` to add a button next to the input that copies the color to the clipboard. You may customize the confirmation message using the `copyMessage` argument:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('color')
    ->copyable(copyMessage: 'Copied!');
```

<DynamicSetting language="php" methods="copyable()" expressions="browser" />

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Customizing the loading placeholder

Pass a view or trusted HTML to `loadingPlaceholder()` to show it while the picker's JavaScript loads:

```php
use Filament\Forms\Components\ColorPicker;
use Illuminate\Support\HtmlString;

ColorPicker::make('color')
    ->loadingPlaceholder(new HtmlString('<span>Loading colors…</span>'));
```

<DynamicSetting language="php" methods="loadingPlaceholder()" expressions="none" />

Keep your placeholder decorative and noninteractive. Filament hides it from assistive technologies and announces that the field is loading.

## Adding affixes

You may place text or icons before and after the input:

```php
use Filament\Forms\Components\ColorPicker;
use Filament\Heroicon;

ColorPicker::make('theme_color')
    ->placeholder('#0ea5e9')
    ->prefixIcon(Heroicon::Swatch);
```

<DynamicSetting language="php" methods="placeholder() prefix() suffix() prefixIcon() suffixIcon() prefixIconColor() suffixIconColor()" expressions="browser" />

## Making the field read-only

A read-only field still submits its value, which users can change with browser tools:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('theme_color')
    ->readOnly();
```

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

## Color picker validation

You may use Laravel's validation rules to validate the values of the color picker:

```php
use Filament\Forms\Components\ColorPicker;

ColorPicker::make('hex_color')
    ->hexColor();

ColorPicker::make('hsl_color')
    ->hsl()
    ->regex('/^hsl\(\s*(\d+)\s*,\s*(\d*(?:\.\d+)?%)\s*,\s*(\d*(?:\.\d+)?%)\)$/');

ColorPicker::make('rgb_color')
    ->rgb()
    ->regex('/^rgb\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\)$/');

ColorPicker::make('rgba_color')
    ->rgba()
    ->regex('/^rgba\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d*(?:\.\d+)?)\)$/');
```

An empty optional field passes these rules, while badly formed text fails them.
