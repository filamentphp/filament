---
title: Textarea
---

## Introduction

A textarea lets you enter multiple lines of text. It submits `null` when empty:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->placeholder('Describe the project');
```

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

See [forms](overview) for labels, [autofocus](overview#autofocusing-a-field-when-the-page-loads) and [live updates](live-updates).

## Resizing the textarea

The textarea starts at two rows and users can resize it vertically. Use `rows()` to set the initial height and `cols()` to set the HTML `cols` attribute. The field fills the available width.

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->rows(5)
    ->cols(60);
```

<DynamicSetting language="php" methods="rows() cols()" expressions="browser" />

### Autosizing the textarea

Use `autosize()` to grow and shrink the textarea with its content instead of resizing it manually. `rows()` sets the minimum height:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->rows(3)
    ->autosize();
```

<DynamicSetting language="php" methods="autosize()" expressions="browser" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `readOnly()` method:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('terms')
    ->readOnly();
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

## Disabling Grammarly checks

If the user has Grammarly installed and you would like to prevent it from analyzing the contents of the textarea, you can use the `disableGrammarly()` method:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('code')
    ->disableGrammarly();
```

To turn off the browser's spell check too, set `spellcheck` to `false` with [`extraInputAttributes()`](overview#adding-extra-html-attributes-to-the-input-element-of-a-field).

<DynamicSetting language="php" methods="disableGrammarly()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/autocomplete) using the `autocomplete()` method. Use `autocomplete(false)` to turn it off:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('address')
    ->autocomplete('street-address');
```

<DynamicSetting language="php" methods="autocomplete()" expressions="browser" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the textarea value using the `trim()` method:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->trim();
```

Filament [strips characters](text-input#stripping-characters), then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type.

Filament reads form state from the JSON request body, so Laravel's `TrimStrings` and `ConvertEmptyStringsToNull` middleware don't change it. A field's [`$rawState`](overview#changing-a-fields-submitted-value) holds the value before field cleanup, including changes made by hooks.

<DynamicSetting language="php" methods="trim()" expressions="none" />

## Textarea validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to textareas.

### Length validation

You may limit the length of the textarea by setting the `minLength()` and `maxLength()` methods:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->minLength(10)
    ->maxLength(500);
```

You can also specify the exact length of the textarea by setting the `length()`:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('summary')
    ->length(100);
```

<DynamicSetting language="php" methods="minLength() maxLength() length()" expressions="browser" />

Use a positive integer to set a limit. Text lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.
