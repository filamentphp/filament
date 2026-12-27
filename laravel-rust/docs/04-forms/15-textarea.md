---
title: Textarea
---

## Introduction

A textarea lets you enter multiple lines of text. It submits `null` when empty, which decodes as `None`:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .placeholder("Describe the project")
```

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

See [forms](overview) for labels, [autofocus](overview#autofocusing-a-field-when-the-page-loads) and [live updates](live-updates).

## Resizing the textarea

The textarea starts at two rows and users can resize it vertically. Use `rows()` to set the initial height and `cols()` to set the HTML `cols` attribute. The field fills the available width.

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .rows(5)
    .cols(60)
```

<DynamicSetting language="rust" methods="rows() cols()" expressions="browser" />

### Autosizing the textarea

Use `autosize()` to grow and shrink the textarea with its content instead of resizing it manually. `rows()` sets the minimum height:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .rows(3)
    .autosize(true)
```

<DynamicSetting language="rust" methods="autosize()" expressions="browser" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `read_only()` method:

```rust
use filament::forms::Textarea;

Textarea::new("terms")
    .read_only(true)
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

## Disabling Grammarly checks

If the user has Grammarly installed and you would like to prevent it from analyzing the contents of the textarea, you can use the `disable_grammarly()` method:

```rust
use filament::forms::Textarea;

Textarea::new("code")
    .disable_grammarly(true)
```

To turn off the browser's spell check too, set `spellcheck` to `false` with [`extra_input_attributes()`](overview#adding-extra-html-attributes-to-the-input-element-of-a-field).

<DynamicSetting language="rust" methods="disable_grammarly()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/autocomplete) using the `autocomplete()` method. Use `"off"` to turn it off:

```rust
use filament::forms::Textarea;

Textarea::new("address")
    .autocomplete("street-address")
```

<DynamicSetting language="rust" methods="autocomplete()" expressions="browser" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the textarea value using the `trim()` method:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .trim(true)
```

Filament [strips characters](text-input#stripping-characters), then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type.

Laravel's default middleware trims form state before Filament receives it, including the line breaks around a textarea's text. [Configure input middleware](../introduction/installation#preserving-form-input) to preserve them. Exceptions match literal paths only, not generated repeater keys.

<DynamicSetting language="rust" methods="trim()" expressions="none" />

## Textarea validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to textareas.

### Length validation

You may limit the length of the textarea by setting the `min_length()` and `max_length()` methods:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .min_length(10)
    .max_length(500)
```

You can also specify the exact length of the textarea by setting the `length()`:

```rust
use filament::forms::Textarea;

Textarea::new("summary")
    .length(100)
```

<DynamicSetting language="rust" methods="min_length() max_length() length()" expressions="browser" />

Use a positive integer to set a limit. Text lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.
