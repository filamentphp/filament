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

Use `autosize(true)` to grow and shrink the textarea with its content instead of resizing it manually. `rows()` sets the minimum height:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .rows(3)
    .autosize(true)
```

<DynamicSetting language="rust" methods="autosize()" expressions="browser" />

## Making the field read-only

Unlike a [disabled field](overview#disabling-a-field), a read-only textarea still receives focus and lets users copy its text:

```rust
use filament::forms::Textarea;

Textarea::new("terms")
    .read_only(true)
```

<DynamicSetting language="rust" methods="read_only()" expressions="browser" />

The value still validates and submits. Users can change it in the browser, so enforce permissions on the server.

## Configuring writing assistance

Use `disable_grammarly(true)` to ask Grammarly to skip the textarea. You may control the browser's spell check separately with [extra input attributes](overview#adding-extra-html-attributes-to-the-input-element-of-a-field):

```rust
use filament::forms::Textarea;

Textarea::new("code")
    .disable_grammarly(true)
    .extra_input_attributes([("spellcheck", "false")])
    .autocomplete("off")
```

<DynamicSetting language="rust" methods="disable_grammarly() autocomplete()" expressions="browser" />

## Trimming whitespace

Use `trim(true)` to remove leading and trailing whitespace before validation and submission. The browser keeps the original text. You may read it with [`context.get("description")`](overview#changing-a-fields-submitted-value):

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .trim(true)
```

<DynamicSetting language="rust" methods="trim()" expressions="none" />

## Validating the text length

Use `min_length()` and `max_length()` for a range, or `length()` for an exact count:

```rust
use filament::forms::Textarea;

Textarea::new("description")
    .min_length(10)
    .max_length(500);

Textarea::new("summary")
    .length(100)
```

<DynamicSetting language="rust" methods="min_length() max_length() length()" expressions="browser" />

Lengths count Unicode code points, so `🙂` counts as one character. The browser limits typing and pasting unless you configure [stripping](text-input#stripping-characters) or trimming, in which case the server checks the cleaned text.
