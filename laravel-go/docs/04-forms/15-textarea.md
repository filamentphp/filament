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

Use `Autosize()` to grow and shrink the textarea with its content instead of resizing it manually. `Rows()` sets the minimum height:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Rows(3).
	Autosize(true)
```

<DynamicSetting language="go" methods="Autosize()" expressions="browser" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `ReadOnly()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("terms").
	ReadOnly(true)
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`Submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

## Disabling Grammarly checks

If the user has Grammarly installed and you would like to prevent it from analyzing the contents of the textarea, you can use the `DisableGrammarly()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("code").
	DisableGrammarly(true)
```

To turn off the browser's spell check too, set `spellcheck` to `false` with [`ExtraInputAttributes()`](overview#adding-extra-html-attributes-to-the-input-element-of-a-field).

<DynamicSetting language="go" methods="DisableGrammarly()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/autocomplete) using the `Autocomplete()` method. Use `"off"` to turn it off:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("address").
	Autocomplete("street-address")
```

<DynamicSetting language="go" methods="Autocomplete()" expressions="browser" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the textarea value using the `Trim()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	Trim(true)
```

Filament [strips characters](text-input#stripping-characters), then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type.

Laravel's default middleware trims fields other than `password`, `password_confirmation` and `current_password` before Filament receives them, including the line breaks around a textarea's text. [Configure input middleware](../introduction/installation#preserving-form-input) to preserve them. Exceptions match literal paths only, not generated repeater keys.

<DynamicSetting language="go" methods="Trim()" expressions="none" />

## Textarea validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to textareas.

### Length validation

You may limit the length of the textarea by setting the `MinLength()` and `MaxLength()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("description").
	MinLength(10).
	MaxLength(500)
```

You can also specify the exact length of the textarea by setting the `Length()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextarea("summary").
	Length(100)
```

<DynamicSetting language="go" methods="MinLength() MaxLength() Length()" expressions="browser" />

Use a positive integer to set a limit. Text lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.
