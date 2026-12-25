---
title: Textarea
---

## Introduction

A textarea lets you enter multiple lines of text. It submits `null` when empty, so decode optional text into a pointer:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Placeholder("Describe the project")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

See [forms](overview) for labels, [autofocus](overview#autofocusing-a-field-when-the-page-loads) and [live updates](live-updates).

## Resizing the textarea

The textarea starts at two rows and users can resize it vertically. Use `Rows()` to set the initial height and `Cols()` to set the HTML `cols` attribute. The field fills the available width.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Rows(5).
	Cols(60)
```

<DynamicSetting language="go" methods="Rows() Cols()" expressions="browser" />

### Autosizing the textarea

Use `Autosize(true)` to grow and shrink the textarea with its content instead of resizing it manually. `Rows()` sets the minimum height:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Rows(3).
	Autosize(true)
```

<DynamicSetting language="go" methods="Autosize()" expressions="browser" />

## Making the field read-only

Unlike a [disabled field](overview#disabling-a-field), a read-only textarea still receives focus and lets users copy its text:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("terms").
	ReadOnly(true)
```

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

The value still validates and submits. Users can change it in the browser, so enforce permissions on the server.

## Configuring writing assistance

Use `DisableGrammarly(true)` to ask Grammarly to skip the textarea. You may control the browser's spell check separately with [extra input attributes](overview#adding-extra-html-attributes-to-the-input-element-of-a-field):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("code").
	DisableGrammarly(true).
	ExtraInputAttributes(map[string]string{"spellcheck": "false"}).
	Autocomplete("off")
```

<DynamicSetting language="go" methods="DisableGrammarly() Autocomplete()" expressions="browser" />

## Trimming whitespace

Use `Trim(true)` to remove leading and trailing whitespace before validation and submission. The browser keeps the original text. You may read it with [`ctx.Get("description")`](overview#changing-a-fields-submitted-value):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Trim(true)
```

<DynamicSetting language="go" methods="Trim()" expressions="none" />

## Validating the text length

Use `MinLength()` and `MaxLength()` for a range, or `Length()` for an exact count:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	MinLength(10).
	MaxLength(500)
```

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("summary").
	Length(100)
```

<DynamicSetting language="go" methods="MinLength() MaxLength() Length()" expressions="browser" />

Lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure [stripping](text-input#stripping-characters) or trimming, in which case the server checks the cleaned text.
