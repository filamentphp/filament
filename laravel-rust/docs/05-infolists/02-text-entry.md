---
title: Text entry
---

## Introduction

Text entries display simple text:

```rust
use filament::infolists::TextEntry;

TextEntry::new("title")
```

## Customizing the color

You may set a color for the text:

```rust
use filament::Color;
use filament::infolists::TextEntry;

TextEntry::new("status")
    .color(Color::Primary)
```

Choose `Color::Gray` (the default), `Color::Primary`, `Color::Success`, `Color::Info`, `Color::Warning`, `Color::Danger` or a Tailwind CSS palette such as `Color::Indigo`.

<DynamicSetting language="rust" methods="color()" expressions="browser" />

## Adding an icon

Text entries may also have an icon:

```rust
use filament::Heroicon;
use filament::infolists::TextEntry;

TextEntry::new("email")
    .icon(Heroicon::OutlinedEnvelope)
```

The icon appears before the text by default. You may move it after the text using `icon_position()`:

```rust
use filament::infolists::TextEntry;
use filament::{Heroicon, IconPosition};

TextEntry::new("email")
    .icon(Heroicon::OutlinedEnvelope)
    .icon_position(IconPosition::After)
```

The icon color defaults to the text color, but you may customize it separately using `icon_color()`:

```rust
use filament::infolists::TextEntry;
use filament::{Color, Heroicon};

TextEntry::new("email")
    .icon(Heroicon::OutlinedEnvelope)
    .icon_color(Color::Primary)
```

<DynamicSetting language="rust" methods="icon() icon_position() icon_color()" expressions="browser" />

## Displaying as a "badge"

You may display the text as a badge using the `badge()` method. Combine it with a [color](#customizing-the-color) that matches each status:

```rust
use filament::infolists::TextEntry;
use filament::{Color, Context};

TextEntry::new("status")
    .badge(true)
    .color(|context: Context| async move {
        Ok(Some(match context.entry_state().as_str() {
            Some("reviewing") => Color::Warning,
            Some("published") => Color::Success,
            Some("rejected") => Color::Danger,
            _ => Color::Gray,
        }))
    })
```

You may add other things to the badge, like an [icon](#adding-an-icon).

<DynamicSetting language="rust" methods="badge()" expressions="browser" />

## Formatting

Use `format_state_using()` to change the displayed text without changing the entry's state. The callback receives the context and the state, and returns the text:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use serde_json::Value;

TextEntry::new("status")
    .format_state_using(|_context: Context, state: Value| async move {
        Ok(match state.as_str() {
            Some("draft") => "Draft",
            Some("published") => "Published",
            _ => "Unknown",
        })
    })
```

Formatting runs on the server. Other callbacks, such as `color()` and `tooltip()`, still read the original state with `context.entry_state()`. A formatted entry updates only when the server renders it, not by following a [browser expression](overview#showing-entries-alongside-fields). Each entry has one format, so `format_state_using()`, the date methods, `numeric()` and `money()` replace each other.

<DynamicSetting language="rust" methods="format_state_using()" expressions="none" />

### Date formatting

You may use the `date()`, `date_time()` and `time()` methods to format the entry's state using [strftime formatting tokens](https://docs.rs/jiff/latest/jiff/fmt/strtime/index.html). They format `YYYY-MM-DD HH:MM:SS` strings (read as UTC), RFC 3339 strings and Unix timestamps. Other values display unchanged. Pass `None` for the default format, `%b %-d, %Y`, `%b %-d, %Y %H:%M:%S` or `%H:%M:%S`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time(None, None)
```

You may pass a custom format to any of them:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time("%b %-d, %Y %H:%M", None)
```

Dates display in English. There are no locale-dependent formats.

#### Relative date formatting

You may use `since()` to format the state relative to now in English, such as “2 days ago”:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .since(None)
```

#### Displaying a formatted date in a tooltip

You may use `date_tooltip()`, `date_time_tooltip()`, `time_tooltip()` or `since_tooltip()` to show a formatted date in a tooltip, often to give more detail:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .since(None)
    .date_time_tooltip(None, None)
```

They take the same arguments as the matching format methods and replace any [`tooltip()`](overview#presenting-the-value).

#### Setting the timezone for date formatting

The last argument of each date method is a timezone. Use `timezone()` to set one for every date method on the entry:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time(None, None)
    .timezone("America/New_York")
```

Without one, dates display in UTC.

<DynamicSetting language="rust" methods="timezone()" expressions="none" />

### Number formatting

The `numeric()` method formats an entry as a number. Its arguments are the number of decimal places, the decimal separator, the thousands separator and the maximum number of decimal places. With `None` for all of them, it shows at most 3 decimal places:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric(None, None, None, None)
```

You may customize the number of decimal places:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric(0, None, None, None)
```

Numbers use English formatting, such as `1,234.5`. You may set the `decimal_separator` and `thousands_separator` yourself:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric(2, ",", ".", None)
```

Set the last argument instead of the first to round to at most that many decimal places without adding trailing zeros.

### Money formatting

The `money()` method formats a number as an amount of an ISO 4217 currency, in English. Its arguments are the currency, a divisor and the number of decimal places:

```rust
use filament::infolists::TextEntry;

TextEntry::new("price")
    .money("EUR", 0, None)
```

Use the divisor to convert stored minor units, such as cents. A divisor of `0` leaves the amount unchanged:

```rust
use filament::infolists::TextEntry;

TextEntry::new("price")
    .money("EUR", 100, None)
```

Without `decimal_places`, the currency's own decimal places apply. Values that aren't numeric display unchanged.

### Rendering Markdown

The `markdown()` method renders the state as Markdown:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .markdown(true)
```

### Rendering HTML

The `html()` method renders the state as HTML:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .html(true)
```

The browser renders Markdown and HTML and sanitizes the result with DOMPurify, removing scripts and event handlers. Install the `marked` and `dompurify` packages described in the [installation guide](../introduction/installation#installing-the-frontend).

Use `prose(true)` to give the rendered content typographic styles for headings, paragraphs and lists. Markdown has them by default.

<DynamicSetting language="rust" methods="prose()" expressions="browser" />

<DynamicSetting language="rust" methods="markdown() html()" expressions="none" />

## Listing multiple values

A text entry displays a list as comma-separated values. You may use `list_with_line_breaks()` to put each value on its own line:

```rust
use filament::infolists::TextEntry;

TextEntry::new("authors")
    .list_with_line_breaks(true)
```

The state may be a JSON list of strings, numbers and booleans. An object, or a list containing one, fails the request, so select a value or list from it. Callbacks such as `color()`, `icon()`, `url()` and `tooltip()` run once for each value and read it with `context.entry_state()`.

### Adding bullet points to the list

You may add a bullet point to each list item using `bulleted()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("authors")
    .bulleted(true)
```

<DynamicSetting language="rust" methods="list_with_line_breaks() bulleted()" expressions="browser" />

### Limiting the number of values in the list

You can limit the number of values in the list using `limit_list()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("authors")
    .list_with_line_breaks(true)
    .limit_list(3)
```

#### Expanding the limited list

You can let users expand and collapse the limited items using `expandable_limited_list()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("authors")
    .list_with_line_breaks(true)
    .limit_list(3)
    .expandable_limited_list(true)
```

This only works with `list_with_line_breaks()` or `bulleted()`, where each item is on its own line. Otherwise, Filament sends only the first items.

### Splitting a single value into multiple list items

You may split a text value into list items using `separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```rust
use filament::infolists::TextEntry;

TextEntry::new("tags")
    .badge(true)
    .separator(",")
```

<DynamicSetting language="rust" methods="limit_list() expandable_limited_list() separator()" expressions="none" />

## Customizing the text size

Text entries use the body text size by default. You may change it to `TextSize::ExtraSmall`, `TextSize::Small`, `TextSize::Medium`, `TextSize::Large` or `TextSize::ExtraLarge`:

```rust
use filament::TextSize;
use filament::infolists::TextEntry;

TextEntry::new("title")
    .size(TextSize::Large)
```

## Customizing the font weight

Text entries have regular font weight by default. You may change it to `FontWeight::Thin`, `FontWeight::ExtraLight`, `FontWeight::Light`, `FontWeight::Medium`, `FontWeight::SemiBold`, `FontWeight::Bold`, `FontWeight::ExtraBold` or `FontWeight::Black`:

```rust
use filament::FontWeight;
use filament::infolists::TextEntry;

TextEntry::new("title")
    .weight(FontWeight::Bold)
```

## Customizing the font family

Text entries use the panel's font by default. You may change it to `FontFamily::Sans`, `FontFamily::Serif` or `FontFamily::Mono`:

```rust
use filament::FontFamily;
use filament::infolists::TextEntry;

TextEntry::new("api_key")
    .label("API key")
    .font_family(FontFamily::Mono)
```

<DynamicSetting language="rust" methods="size() weight() font_family()" expressions="browser" />

## Handling long text

### Limiting text length

You may `limit()` the length of the entry's value. The second argument is appended to truncated text:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .limit(50, "...")
```

You may append any other string:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .limit(50, " (more)")
```

### Limiting word count

You may limit the number of `words()` displayed in the entry:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .words(10, "...")
```

Pass `None` as the first argument of either method to remove the limit. Neither limit applies to Markdown or HTML.

<DynamicSetting language="rust" methods="limit() words()" expressions="none" />

### Limiting text to a specific number of lines

You may clamp the text to a number of lines using `line_clamp()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .line_clamp(2)
```

### Preventing text wrapping

Text wraps to the next line by default. You can prevent this using `wrap(false)`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .wrap(false)
```

<DynamicSetting language="rust" methods="line_clamp()" expressions="none" />

<DynamicSetting language="rust" methods="wrap()" expressions="browser" />

## Adding a prefix or suffix

You may add text before or after the value using `prefix()` and `suffix()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("domain")
    .prefix("https://")
    .suffix(".com")
```

<DynamicSetting language="rust" methods="prefix() suffix()" expressions="none" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, so clicking it copies the text to the clipboard. Optionally specify a confirmation message and its duration in milliseconds:

```rust
use filament::infolists::TextEntry;

TextEntry::new("api_key")
    .label("API key")
    .copyable(true)
    .copy_message("API key copied")
    .copy_message_duration(1500)
```

Use `copyable_state()` to copy a different value from the one displayed. The message defaults to “Copied”, and a blank message restores it. Copying needs a secure (HTTPS) connection. An entry with a [URL](overview#presenting-the-value) opens the link instead.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

<DynamicSetting language="rust" methods="copyable_state() copy_message_duration()" expressions="none" />

## Adding suffix and prefix actions

You may place [actions](../actions/overview) before and after the entry using `prefix_actions()` and `suffix_actions()`. Each takes a list, even for one action:

```rust
use filament::actions::Action;
use filament::infolists::TextEntry;

TextEntry::new("cost")
    .prefix("€")
    .suffix_actions([Action::new("copyCostToPrice")])
```
