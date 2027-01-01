---
title: Color picker
---

## Introduction

The color picker lets users pick a color visually or type its value. By default, it stores the color in HEX format:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewColorPicker("color")
```

Users can pick a color in a panel or type any value, which stays as they typed it until [validation](#color-picker-validation) checks it. An empty field submits `nil`, so decode an optional color into a pointer.

## Setting the color format

While HEX format is used by default, you can choose which color format to use:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var hsl = forms.NewColorPicker("hsl_color").
	HSL()

var rgb = forms.NewColorPicker("rgb_color").
	RGB()

var rgba = forms.NewColorPicker("rgba_color").
	RGBA()
```

Colors picked in the panel are written in this format, such as `hsl(210, 80%, 50%)` or `rgba(59, 130, 246, 0.5)`. Only RGBA includes transparency, with an opacity slider in the panel.

`Format()` takes a `forms.ColorFormat`, such as `forms.ColorFormatHSL`. An unsupported format stops the app from starting, or fails the request when a callback returns it.

<DynamicSetting language="go" methods="Format()" expressions="none" />

## Offering preset colors

You may list colors below the picker, such as your brand's palette, using the `PresetColors()` method. Clicking a preset color selects it:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewColorPicker("color").
	PresetColors([][2]string{
		{"#ef4444", "Red"},
		{"#f59e0b", "Amber"},
		{"#3b82f6", "Blue"},
		{"#111827", ""},
	})
```

<DynamicSetting language="go" methods="PresetColors()" expressions="none" />

Each pair holds a color and the label that screen readers announce and that is shown when hovering over it. A color with an empty label is used as its own label, and you may pass a `[]string` of colors to label them all this way.

Preset colors are saved exactly as they are written, so write them in the [format of the color picker](#setting-the-color-format). The preset color that matches the current state is highlighted.

## Picking a color from the screen

You may add a button to pick a color from anywhere on the screen using the `EyeDropper()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewColorPicker("color").
	EyeDropper(true)
```

<DynamicSetting language="go" methods="EyeDropper()" expressions="browser" />

The picked color is converted to the [format of the color picker](#setting-the-color-format). The button uses the browser's [EyeDropper API](https://developer.mozilla.org/en-US/docs/Web/API/EyeDropper_API), and is hidden in browsers that do not support it.

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Allowing the color to be copied to the clipboard

Use `Copyable()` to add a button next to the input that copies the color to the clipboard. You may customize the confirmation message using `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewColorPicker("color").
	Copyable(true).
	CopyMessage("Copied!")
```

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

> [!WARNING]
> This feature only works when SSL is enabled for the app.

## Customizing the loading placeholder

Pass trusted HTML to `LoadingPlaceholder()` to show it while the picker's JavaScript loads:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewColorPicker("color").
	LoadingPlaceholder(filament.HTMLString("<span>Loading colors…</span>"))
```

<DynamicSetting language="go" methods="LoadingPlaceholder()" expressions="none" />

Keep your placeholder decorative and noninteractive. Filament hides it from assistive technologies and announces that the field is loading.

## Adding affixes

You may place text or icons before and after the input:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewColorPicker("theme_color").
	Placeholder("#0ea5e9").
	PrefixIcon(filament.HeroiconSwatch)
```

<DynamicSetting language="go" methods="Placeholder() Prefix() Suffix() PrefixIcon() SuffixIcon() PrefixIconColor() SuffixIconColor()" expressions="browser" />

## Making the field read-only

A read-only field still submits its value, which users can change with browser tools:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewColorPicker("theme_color").
	ReadOnly(true)
```

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

## Color picker validation

You may use Laravel Go's validation rules to validate the values of the color picker:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

var hex = forms.NewColorPicker("hex_color").
	HexColor()

var hsl = forms.NewColorPicker("hsl_color").
	HSL().
	Regex(`^hsl\(\s*(\d+)\s*,\s*(\d*(?:\.\d+)?%)\s*,\s*(\d*(?:\.\d+)?%)\)$`)

var rgb = forms.NewColorPicker("rgb_color").
	RGB().
	Regex(`^rgb\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\)$`)

var rgba = forms.NewColorPicker("rgba_color").
	RGBA().
	Regex(`^rgba\((\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d*(?:\.\d+)?)\)$`)
```

An empty optional field passes these rules, while badly formed text fails them.
