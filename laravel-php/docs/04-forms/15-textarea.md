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

Unlike a [disabled field](overview#disabling-a-field), a read-only textarea still receives focus and lets users copy its text:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('terms')
    ->readOnly();
```

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

The value still validates and submits. Users can change it in the browser, so enforce permissions on the server.

## Configuring writing assistance

Use `disableGrammarly()` to ask Grammarly to skip the textarea. You may control the browser's spell check separately with [extra input attributes](overview#adding-extra-html-attributes-to-the-input-element-of-a-field):

```php
use Filament\Forms\Components\Textarea;

Textarea::make('code')
    ->disableGrammarly()
    ->extraInputAttributes(['spellcheck' => 'false'])
    ->autocomplete(false);
```

<DynamicSetting language="php" methods="disableGrammarly() autocomplete()" expressions="browser" />

## Trimming whitespace

Use `trim()` to remove leading and trailing whitespace before validation and submission. The browser keeps the original text. You may read it with `$get('description')` or [`$rawState`](overview#changing-a-fields-submitted-value):

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->trim();
```

<DynamicSetting language="php" methods="trim()" expressions="none" />

## Validating the text length

Use `minLength()` and `maxLength()` for a range, or `length()` for an exact count:

```php
use Filament\Forms\Components\Textarea;

Textarea::make('description')
    ->minLength(10)
    ->maxLength(500);

Textarea::make('summary')
    ->length(100);
```

<DynamicSetting language="php" methods="minLength() maxLength() length()" expressions="browser" />

Lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure [stripping](text-input#stripping-characters) or trimming, in which case the server checks the cleaned text.
