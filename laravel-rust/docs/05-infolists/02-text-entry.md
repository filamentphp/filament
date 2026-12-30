---
title: Text entry
---

## Introduction

Text entries display simple text:

```rust
use filament::infolists::TextEntry;

TextEntry::new("title")
```

Use `TextEntry::from_attribute(OrderAttribute::Status)` to display an [enum's label, color and icon](../resources/enums#displaying-enum-values). `without_color()` and `without_icon()` suppress the enum's settings.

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
        Ok(match context.entry_state().as_str() {
            Some("reviewing") => Color::Warning,
            Some("published") => Color::Success,
            Some("rejected") => Color::Danger,
            _ => Color::Gray,
        })
    })
```

You may add other things to the badge, like an [icon](#adding-an-icon).

<DynamicSetting language="rust" methods="badge()" expressions="browser" />

## Formatting

Use `format_state_using()` to change the displayed text without changing the entry's state. The callback receives the context and the state, and returns the text:

```rust
use filament::infolists::TextEntry;
use serde_json::Value;

TextEntry::new("status")
    .format_state_using(|_context, state: Value| async move {
        Ok(match state.as_str() {
            Some("draft") => "Draft",
            Some("published") => "Published",
            _ => "Unknown",
        })
    })
```

Other callbacks, such as `color()` and `tooltip()`, still read the original state with `context.entry_state()`. Formatting runs on the server, so a formatted entry doesn't follow a [browser expression](overview#showing-entries-alongside-fields).

Each entry has one format, so `format_state_using()`, the date methods, `numeric()` and `money()` replace each other. Use `without_format_state_using()` to remove the format.

<DynamicSetting language="rust" methods="format_state_using()" expressions="none" />

### Date formatting

You may use the `date()`, `date_time()` and `time()` methods to format the entry's state. They read `YYYY-MM-DD HH:MM:SS` strings (read as UTC), RFC 3339 strings and Unix timestamps. Other values display unchanged:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time()
```

They default to the `%b %-d, %Y`, `%b %-d, %Y %H:%M:%S` and `%H:%M:%S` formats. You may set a custom [strftime format](https://docs.rs/jiff/latest/jiff/fmt/strtime/index.html) with `date_format()`, `date_time_format()` or `time_format()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time()
    .date_time_format("%-d %B %Y %H:%M")
```

#### Localizing dates and times

Dates, times, relative text and tooltips use Laravel's locale for the current request. You may set it in middleware with `laravel::lang::set_locale("fr")`. Unsupported locales fall back to English.

The locale translates month, weekday and AM/PM names without changing your format or time zone.

#### Relative date formatting

You may use `since()` to format the state relative to now, such as “2 days ago”:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .since()
```

#### Displaying a formatted date in a tooltip

You may use `date_tooltip()`, `date_time_tooltip()`, `time_tooltip()` or `since_tooltip()` to show a formatted date in a tooltip, often to give more detail:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .since()
    .date_time_tooltip()
```

Use `date_tooltip_format()`, `date_time_tooltip_format()` or `time_tooltip_format()` to set the tooltip's format. These methods replace any [`tooltip()`](overview#presenting-the-value).

#### Setting the timezone for date formatting

Use `timezone()` to set an IANA time zone for the entry's dates and date tooltips:

```rust
use filament::infolists::TextEntry;

TextEntry::new("created_at")
    .date_time()
    .timezone("America/New_York")
```

Without one, dates display in UTC.

<DynamicSetting language="rust" methods="timezone() date_format() date_time_format() time_format() date_tooltip_format() date_time_tooltip_format() time_tooltip_format()" expressions="none" />

### Number formatting

The `numeric()` method formats an entry as a number:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric()
```

It reads numbers and numeric text, formats them in English with commas between thousands and shows up to three decimal places. Other values display unchanged. You may customize the number of decimal places with `numeric_decimal_places()`, or use `numeric_max_decimal_places()` to round to at most that many without trailing zeros:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric()
    .numeric_decimal_places(0)
```

Use `numeric_locale()` to display numbers in another locale, or `without_numeric_locale()` to restore English:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric()
    .numeric_locale("de-DE")
```

Setting `numeric_decimal_separator()` or `numeric_thousands_separator()` overrides the locale. An empty thousands separator removes it:

```rust
use filament::infolists::TextEntry;

TextEntry::new("stock")
    .numeric()
    .numeric_decimal_places(2)
    .numeric_decimal_separator(",")
    .numeric_thousands_separator(".")
```

Use `without_numeric_decimal_separator()` and `without_numeric_thousands_separator()` to clear inherited overrides. Once both are clear, `numeric_locale()` applies again.

<DynamicSetting language="rust" methods="numeric_decimal_places() numeric_max_decimal_places() numeric_locale() numeric_decimal_separator() numeric_thousands_separator()" expressions="none" />

### Money formatting

The `money()` method formats a number as an amount of an ISO 4217 currency:

```rust
use filament::infolists::TextEntry;

TextEntry::new("price")
    .money("EUR")
```

Use `money_divide_by()` to convert stored minor units, such as cents, and `money_locale()` to display the amount in another locale:

```rust
use filament::infolists::TextEntry;

TextEntry::new("price")
    .money("EUR")
    .money_divide_by(100)
    .money_locale("de-DE")
```

This displays `123450` as `1.234,50 €`. Use `without_money_locale()` to restore English or `money_decimal_places()` to override the currency's precision.

An empty currency uses USD. Values that aren't numeric display unchanged.

Both `numeric_locale()` and `money_locale()` accept a callback. For example, you can use the locale saved in the user's session:

```rust
use filament::Context;
use filament::infolists::TextEntry;

TextEntry::new("price")
    .money("EUR")
    .money_locale(|context: Context| async move {
        Ok(context.request().session()?.get::<String>("locale").unwrap_or_default())
    })
```

With a locale set, the browser formats the rounded number. If a character limit shortens it, the entry displays the shortened digits without localization.

<DynamicSetting language="rust" methods="money() money_divide_by() money_decimal_places() money_locale()" expressions="none" />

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

#### Returning HTML from a formatter

Strings display literally by default. To mark an individual result as HTML, return an `HtmlString` from `format_state_using()`:

```rust
use filament::HtmlString;
use filament::infolists::TextEntry;

TextEntry::new("reference")
    .format_state_using(|_context, state| async move {
        let reference = state.as_str().unwrap_or_default()
            .replace('&', "&amp;")
            .replace('<', "&lt;")
            .replace('>', "&gt;");

        Ok(HtmlString::new(format!("<strong>{reference}</strong>")))
    })
```

Filament sanitizes `HtmlString` without parsing it as Markdown. It can include CSS classes and images, so escape interpolated values and check image URLs. Use ordinary strings for user content.

For [rich editor content](../forms/rich-editor#rendering-rich-content), pass the editor's `RichContent` configuration to `rich_content()` to display HTML or a TipTap document with its colors, alignment, grids and tables. Ordinary `html(true)` removes inline styles.

Links inside the content become plain text when the entry has a URL, an action or copying enabled.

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

Users can expand the list only when `list_with_line_breaks()` or `bulleted()` puts each item on its own line. If an expression controls either setting, Filament sends all items for the expandable list even when it starts inline.

### Splitting a single value into multiple list items

You may split a text value into list items using `separator()`. This is useful for displaying comma-separated tags [as badges](#displaying-as-a-badge):

```rust
use filament::infolists::TextEntry;

TextEntry::new("tags")
    .badge(true)
    .separator(",")
```

<DynamicSetting language="rust" methods="limit_list() expandable_limited_list() separator()" expressions="none" />

## Aggregating relationships

Use `counts()` to count records in a loaded relationship, or `sum()`, `avg()`, `min()` and `max()` to summarize a numeric column. Load only the rows the user may see on the [subject](overview#reading-a-subject-and-related-data):

```rust
use filament::infolists::TextEntry;

TextEntry::new("orders_count")
    .counts("orders")
    .placeholder("Not loaded");

TextEntry::new("subtotal")
    .sum("orders", "total")
    .money("EUR")
```

Filament reads a list or keyed object from the current JSON subject without querying for more rows. A missing or `null` relationship has no value. An empty collection has a count of zero.

Column summaries skip `null` and have no value if no numbers remain. Missing or nonnumeric columns fail the request.

For a typed subject or a subset of rows, return the rows as a `serde_json::Value` from a callback. The column name may also come from a callback:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use laravel::OrAbort;
use serde_json::json;

struct Customer {
    orders: Vec<Order>,
}

struct Order {
    paid: bool,
    total: i64,
}

TextEntry::new("paid_total")
    .sum(
        |context: Context| async move {
            let customer = context.subject::<Customer>()?.or_abort(404)?;

            Ok(customer.orders.iter()
                .filter(|order| order.paid)
                .map(|order| json!({ "total": order.total }))
                .collect())
        },
        "total",
    )
```

<DynamicSetting language="rust" methods="counts() sum() avg() min() max()" expressions="none" />

If you load one page of orders, the summary covers only that page. For a total across all authorized orders, calculate it in your query and pass the result through `state()` instead:

```rust
use filament::Context;
use filament::infolists::TextEntry;
use laravel::OrAbort;
use serde_json::Value;

TextEntry::new("total")
    .state(|context: Context| async move {
        let subject = context.subject::<Value>()?.or_abort(404)?;

        Ok(subject["orders_sum_total"].clone())
    })
    .money("EUR")
```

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

You may `limit()` the length of the entry's value. Truncated text ends with `...`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .limit(50)
```

You may use `limit_end()` to append any other string, or an empty one to append nothing:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .limit(50)
    .limit_end(" (more)")
```

### Limiting word count

You may limit the number of `words()` displayed in the entry:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .words(10)
```

`words_end()` sets its end text in the same way. Neither limit applies to Markdown or HTML.

Use `without_limit()` to remove a character limit or `without_words()` to remove a word limit. Setting a limit to `0` leaves the text intact but still prevents the browser from updating the entry's state without a request.

<DynamicSetting language="rust" methods="limit() limit_end() words() words_end()" expressions="none" />

The entry sends only the shortened text by default. If the user may see the full value, you can show it on hover and keyboard focus and let them copy it:

```rust
use filament::Context;
use filament::infolists::TextEntry;

let full_text = |context: Context| async move {
    Ok(context.entry_state().as_str().unwrap_or_default().to_owned())
};

TextEntry::new("description")
    .words(10)
    .tooltip(full_text)
    .copyable(true)
    .copyable_state(full_text)
```

Keep essential details visible in the entry or its helper text, since touch users may miss a tooltip.

### Limiting text to a specific number of lines

You may clamp the text to a number of lines using `line_clamp()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("description")
    .line_clamp(2)
```

Clamping only changes what is visible. The browser still receives and copies the full text.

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

Use `copyable()` to let the user click the text to copy it to the clipboard. You may customize the confirmation message using `copy_message()`:

```rust
use filament::infolists::TextEntry;

TextEntry::new("api_key")
    .label("API key")
    .copyable(true)
    .copy_message("API key copied")
```

By default, copying uses the displayed plain text, including the prefix and suffix, without Markdown or HTML tags. `copyable_state()` overrides it. Copying needs a secure (HTTPS) connection. A [URL](overview#presenting-the-value) or action on the value takes precedence.

<DynamicSetting language="rust" methods="copyable() copy_message()" expressions="browser" />

<DynamicSetting language="rust" methods="copyable_state()" expressions="none" />

## Adding suffix and prefix actions

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger.

You may place an [action](../actions/overview) before or after the entry using `prefix_action()` or `suffix_action()`:

```rust
use filament::actions::Action;
use filament::infolists::TextEntry;
use filament::Heroicon;

TextEntry::new("cost")
    .prefix("€")
    .suffix_action(Action::new("copyCostToPrice").icon(Heroicon::DocumentDuplicate))
```

Use `prefix_actions()` and `suffix_actions()` to add several. Each call appends actions in the order you register them.
