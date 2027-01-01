---
title: Text column
---

## Introduction

Text columns display simple text:

```rust
use filament::tables::TextColumn;

fn title<A>() -> TextColumn<A> {
    TextColumn::new("title")
}
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

Callbacks read the original value with `context.column_state()` and the row with `context.column_record()`. The row holds the table's visible columns and anything you load with [`requires()`](overview#loading-attributes-for-a-calculation).

## Customizing the color

You may set a color for the text:

```rust
use filament::Color;
use filament::tables::TextColumn;

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .color(Color::Primary)
}
```

Choose `Color::Gray` (the default), `Color::Primary`, `Color::Success`, `Color::Info`, `Color::Warning`, `Color::Danger` or a Tailwind CSS palette such as `Color::Indigo`.

## Adding an icon

Text columns may also have an icon:

```rust
use filament::Heroicon;
use filament::tables::TextColumn;

fn email<A>() -> TextColumn<A> {
    TextColumn::new("email")
        .icon(Heroicon::OutlinedEnvelope)
}
```

The icon appears before the text by default. You may move it after the text using `icon_position()`, and give it its own color using `icon_color()`:

```rust
use filament::tables::TextColumn;
use filament::{Color, Heroicon, IconPosition};

fn email<A>() -> TextColumn<A> {
    TextColumn::new("email")
        .icon(Heroicon::OutlinedEnvelope)
        .icon_position(IconPosition::After)
        .icon_color(Color::Primary)
}
```

<DynamicSetting language="rust" methods="color() icon() icon_position() icon_color()" expressions="server" />

## Displaying as a "badge"

You may display the text as a badge using the `badge()` method. Combine it with a [color](#customizing-the-color) that matches each status:

```rust
use filament::tables::TextColumn;
use filament::{Color, Context};

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .badge(true)
        .color(|context: Context| async move {
            Ok(match context.column_state().as_str() {
                Some("reviewing") => Color::Warning,
                Some("published") => Color::Success,
                Some("rejected") => Color::Danger,
                _ => Color::Gray,
            })
        })
}
```

<DynamicSetting language="rust" methods="badge()" expressions="server" />

Use `TextColumn::from_attribute(OrderAttribute::Status)` to display an [enum's label, color and icon](../resources/enums#displaying-enum-values). Use `without_color()` or `without_icon()` to hide the enum's color or icon.

## Formatting

Use `format_state_using()` to change the displayed text. The callback receives the context and the state, and returns the text:

```rust
use filament::tables::TextColumn;

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .format_state_using(|_context, state| async move {
            Ok(match state.as_str() {
                Some("draft") => "Draft",
                Some("published") => "Published",
                _ => "Unknown",
            })
        })
}
```

Other callbacks, such as `color()` and `tooltip()`, still read the original state. Each column has one format, so `format_state_using()`, the date methods, `numeric()` and `money()` replace each other. Use `without_format_state_using()` to remove the format.

<DynamicSetting language="rust" methods="format_state_using()" expressions="none" />

By default, a `TextColumn` bound to a model column of type `Timestamp` or `Option<Timestamp>` displays the date and time in UTC, such as `2026-04-03 12:09:51`.

### Date formatting

You may use the `date()`, `date_time()` and `time()` methods to format the column's state. They read `YYYY-MM-DD HH:MM:SS` strings (read as UTC), RFC 3339 strings and Unix timestamps. Set a custom [strftime format](https://docs.rs/jiff/latest/jiff/fmt/strtime/index.html) with `date_format()`, `date_time_format()` or `time_format()`:

```rust
use filament::tables::TextColumn;

fn created_at<A>() -> TextColumn<A> {
    TextColumn::new("created_at")
        .date_time()
        .date_time_format("%-d %B %Y %H:%M")
}
```

Dates use Laravel's locale for the current request, as described for [text entries](../infolists/text-entry#localizing-dates-and-times).

#### Relative date formatting

You may use `since()` to format the state relative to now, such as "3 days ago":

```rust
use filament::tables::TextColumn;

fn created_at<A>() -> TextColumn<A> {
    TextColumn::new("created_at")
        .since()
}
```

#### Displaying a formatted date in a tooltip

You may use `date_tooltip()`, `date_time_tooltip()`, `time_tooltip()` or `since_tooltip()` to show a formatted date in a tooltip:

```rust
use filament::tables::TextColumn;

fn created_at<A>() -> TextColumn<A> {
    TextColumn::new("created_at")
        .since()
        .date_time_tooltip()
}
```

Use `date_tooltip_format()`, `date_time_tooltip_format()` or `time_tooltip_format()` to set the tooltip's format. These methods replace any [`tooltip()`](#adding-a-tooltip).

#### Setting the timezone for date formatting

Use `timezone()` to set an IANA time zone for the column's dates and date tooltips:

```rust
use filament::tables::TextColumn;

fn created_at<A>() -> TextColumn<A> {
    TextColumn::new("created_at")
        .date_time()
        .timezone("America/New_York")
}
```

Without one, dates display in UTC.

### Number formatting

The `numeric()` method formats a column as a number with commas between thousands:

```rust
use filament::tables::TextColumn;

fn stock<A>() -> TextColumn<A> {
    TextColumn::new("stock")
        .numeric()
        .numeric_decimal_places(0)
}
```

You may also use `numeric_locale()`, or set `numeric_decimal_separator()` and `numeric_thousands_separator()` yourself, as for [text entries](../infolists/text-entry#number-formatting).

### Money formatting

The `money()` method formats a number as an amount of an ISO 4217 currency. Use `money_divide_by()` to convert stored minor units, such as cents:

```rust
use filament::tables::TextColumn;

fn price<A>() -> TextColumn<A> {
    TextColumn::new("price")
        .money("EUR")
        .money_divide_by(100)
}
```

### Rendering Markdown

The `markdown()` method renders the state as Markdown:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .markdown(true)
}
```

### Rendering HTML

The `html()` method renders the state as HTML:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .html(true)
}
```

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

<DynamicSetting language="rust" methods="markdown() html()" expressions="none" />

#### Returning HTML from a formatter

Strings display literally by default. To mark an individual result as HTML, return an `HtmlString` from `format_state_using()`:

```rust
use filament::HtmlString;
use filament::tables::TextColumn;

fn reference<A>() -> TextColumn<A> {
    TextColumn::new("reference")
        .format_state_using(|_context, state| async move {
            let reference = state.as_str().unwrap_or_default()
                .replace('&', "&amp;")
                .replace('<', "&lt;")
                .replace('>', "&gt;");

            Ok(HtmlString::new(format!("<strong>{reference}</strong>")))
        })
}
```

Escape interpolated values, and use ordinary strings for user content.

## Displaying a description

Descriptions display smaller text below the value:

```rust
use filament::Context;
use filament::tables::TextColumn;

fn title<A>() -> TextColumn<A> {
    TextColumn::new("title")
        .requires(["subtitle"])
        .description(|context: Context| async move {
            Ok(context.column_record()
                .and_then(|record| record.attributes.get("subtitle"))
                .and_then(|subtitle| subtitle.as_str())
                .unwrap_or_default()
                .to_owned())
        })
}
```

Use `description_above()` to display a description above the value. A column may have one description above and one below:

```rust
use filament::tables::TextColumn;

fn title<A>() -> TextColumn<A> {
    TextColumn::new("title")
        .description_above("Internal")
        .description("Reviewed")
}
```

A later call replaces the description in the same position, and empty text removes it.

<DynamicSetting language="rust" methods="description() description_above()" expressions="none" />

## Setting a default value

Use `default()` to display a value when the record's value is `null`, blank text or an empty list:

```rust
use filament::tables::TextColumn;

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .default("draft")
}
```

<DynamicSetting language="rust" methods="default()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in an empty cell, without treating it as the value:

```rust
use filament::tables::TextColumn;

fn notes<A>() -> TextColumn<A> {
    TextColumn::new("notes")
        .placeholder("No notes")
}
```

<DynamicSetting language="rust" methods="placeholder()" expressions="server" />

## Listing multiple values

A text column displays a list as comma-separated values. You may use `list_with_line_breaks()` to put each value on its own line, or `bulleted()` to add a bullet point to each one:

```rust
use filament::tables::TextColumn;

fn authors<A>() -> TextColumn<A> {
    TextColumn::new("authors")
        .list_with_line_breaks(true)
}
```

Callbacks such as `color()`, `icon()` and `tooltip()` run once for each value. `badge()` receives the whole list.

<DynamicSetting language="rust" methods="list_with_line_breaks() bulleted()" expressions="server" />

### Limiting the number of values in the list

You can limit the number of values in the list using `limit_list()`. The cell shows how many items it left out:

```rust
use filament::tables::TextColumn;

fn authors<A>() -> TextColumn<A> {
    TextColumn::new("authors")
        .list_with_line_breaks(true)
        .limit_list(3)
}
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `expandable_limited_list()`:

```rust
use filament::tables::TextColumn;

fn authors<A>() -> TextColumn<A> {
    TextColumn::new("authors")
        .list_with_line_breaks(true)
        .limit_list(3)
        .expandable_limited_list(true)
}
```

Users can expand the list only when `list_with_line_breaks()` or `bulleted()` puts each item on its own line.

### Splitting a single value into multiple list items

You may split a text value into list items using `separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```rust
use filament::tables::TextColumn;

fn tags<A>() -> TextColumn<A> {
    TextColumn::new("tags")
        .badge(true)
        .separator(",")
}
```

<DynamicSetting language="rust" methods="limit_list() expandable_limited_list() separator()" expressions="none" />

## Customizing the text size

Text columns use the body text size by default. You may change it to `TextSize::ExtraSmall`, `TextSize::Small`, `TextSize::Medium`, `TextSize::Large` or `TextSize::ExtraLarge`:

```rust
use filament::TextSize;
use filament::tables::TextColumn;

fn title<A>() -> TextColumn<A> {
    TextColumn::new("title")
        .size(TextSize::Large)
}
```

## Customizing the font weight

Text columns have regular font weight by default. You may change it to `FontWeight::Thin`, `FontWeight::ExtraLight`, `FontWeight::Light`, `FontWeight::Medium`, `FontWeight::SemiBold`, `FontWeight::Bold`, `FontWeight::ExtraBold` or `FontWeight::Black`:

```rust
use filament::FontWeight;
use filament::tables::TextColumn;

fn title<A>() -> TextColumn<A> {
    TextColumn::new("title")
        .weight(FontWeight::Bold)
}
```

## Customizing the font family

Text columns use the panel's font by default. You may change it to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono`:

```rust
use filament::FontFamily;
use filament::tables::TextColumn;

fn sku<A>() -> TextColumn<A> {
    TextColumn::new("sku")
        .font_family(FontFamily::Mono)
}
```

<DynamicSetting language="rust" methods="size() weight() font_family()" expressions="server" />

## Handling long text

### Limiting text length

You may `limit()` the length of the column's value. Truncated text ends with `...`:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .limit(50)
}
```

You may use `limit_end()` to append any other string, or an empty one to append nothing:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .limit(50)
        .limit_end(" (more)")
}
```

### Limiting word count

You may limit the number of `words()` displayed in the column:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .words(10)
}
```

`words_end()` sets its end text in the same way. Use `without_limit()` or `without_words()` to remove a limit. Neither limit applies to Markdown or HTML.

The cell sends only the shortened text. If the user may see the full value, show it in a [tooltip](#adding-a-tooltip) and let them [copy it](#allowing-the-text-to-be-copied-to-the-clipboard):

```rust
use filament::Context;
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    let full_text = |context: Context| async move {
        Ok(context.column_state().as_str().unwrap_or_default().to_owned())
    };

    TextColumn::new("description")
        .words(10)
        .tooltip(full_text)
        .copyable(true)
        .copyable_state(full_text)
}
```

<DynamicSetting language="rust" methods="limit() limit_end() words() words_end()" expressions="none" />

### Allowing text wrapping

Text columns don't wrap by default. Use `wrap()` to let the text continue on the next line:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .wrap(true)
}
```

<DynamicSetting language="rust" methods="wrap()" expressions="server" />

#### Limiting text to a specific number of lines

You may clamp wrapped text to a number of lines using `line_clamp()`. Clamping only changes what is visible. The browser still receives and copies the full text:

```rust
use filament::tables::TextColumn;

fn description<A>() -> TextColumn<A> {
    TextColumn::new("description")
        .wrap(true)
        .line_clamp(2)
}
```

<DynamicSetting language="rust" methods="line_clamp()" expressions="none" />

## Adding a prefix or suffix

You may add text before or after the value using `prefix()` and `suffix()`:

```rust
use filament::tables::TextColumn;

fn domain<A>() -> TextColumn<A> {
    TextColumn::new("domain")
        .prefix("https://")
        .suffix(".com")
}
```

<DynamicSetting language="rust" methods="prefix() suffix()" expressions="none" />

## Adding a tooltip

Use `tooltip()` to show text on hover and keyboard focus:

```rust
use filament::tables::TextColumn;

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .tooltip("Updated nightly")
}
```

<DynamicSetting language="rust" methods="tooltip()" expressions="server" />

## Allowing the text to be copied to the clipboard

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::tables::TextColumn;

fn email<A>() -> TextColumn<A> {
    TextColumn::new("email")
        .copyable(true)
        .copy_message("Email address copied")
}
```

Copying doesn't open the record. By default, it uses the displayed plain text, including the prefix and suffix. `copyable_state()` overrides it. Copying needs a secure (HTTPS) connection.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="server" />

<DynamicSetting language="rust" methods="copyable_state()" expressions="none" />
