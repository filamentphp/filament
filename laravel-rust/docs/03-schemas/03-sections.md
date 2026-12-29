---
title: Sections
---

## Introduction

You may want to separate your fields into sections, each with a heading and description. To do this, you can use a section component:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .schema([TextInput::new("requests_per_minute").numeric()])
```

<DynamicSetting language="rust" methods="heading() description()" expressions="browser" />

You can also use a section without a header, which just wraps the components in a simple card. Pass an empty heading, as in `Section::new("")`, and leave out the description:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("")
    .schema([TextInput::new("site_name")])
```

## Adding an icon to the section's header

You may add an icon to the section's header using the `icon()` method. `icon_color()` changes its color, and `icon_size()` accepts `IconSize::Small`, `IconSize::Medium` or `IconSize::Large` (the default):

```rust
use filament::schemas::{Section, Text};
use filament::{Color, Heroicon, IconSize};

Section::new("Cart")
    .description("The items you have selected for purchase")
    .icon(Heroicon::ShoppingBag)
    .icon_color(Color::Primary)
    .icon_size(IconSize::Medium)
    .schema([Text::new("Your cart is empty.")])
```

<DynamicSetting language="rust" methods="icon() icon_color() icon_size()" expressions="browser" />

## Setting the heading level

The section inherits the [schema's heading level](layouts#setting-the-starting-heading-level). You may override it using `heading_level()`, from `HeadingLevel::H1` to `HeadingLevel::H6`:

```rust
use filament::schemas::{HeadingLevel, Section};

Section::new("Billing")
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading_level()" expressions="browser" />

## Positioning the heading and description aside

You may use `aside()` to align the heading and description on the left, and the components inside a card on the right. They stack when the section is narrower than `64rem`:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .aside(true)
    .schema([TextInput::new("requests_per_minute").numeric()])
```

<DynamicSetting language="rust" methods="aside()" expressions="browser" />

### Positioning the content before the heading

Use `content_before()` with `aside()` to position the content before the heading and description on wide sections:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Rate limiting")
    .aside(true)
    .content_before(true)
    .schema([TextInput::new("requests_per_minute").numeric()])
```

<DynamicSetting language="rust" methods="content_before()" expressions="browser" />

## Collapsing sections

Sections may be `collapsible()` to optionally hide long content:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Cart")
    .description("The items you have selected for purchase")
    .schema([TextInput::new("coupon_code")])
    .collapsible(true)
```

Your sections may be `collapsed()` by default, which also makes them collapsible unless you set `collapsible()` yourself:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Cart")
    .description("The items you have selected for purchase")
    .schema([TextInput::new("coupon_code")])
    .collapsed(true)
```

<DynamicSetting language="rust" methods="collapsible() collapsed()" expressions="browser" />

Aside sections don't collapse. A collapsed section's fields still fill, validate and submit, so collapsing doesn't protect sensitive data.

### Persisting collapsed sections in the user's browser

You may remember whether the user collapsed a section in local storage using `persist_collapsed()`, so it stays that way when they reload the page. The choice is stored under the section's [key](#setting-a-sections-key):

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Cart")
    .schema([TextInput::new("coupon_code")])
    .collapsible(true)
    .persist_collapsed(true)
```

<DynamicSetting language="rust" methods="persist_collapsed()" expressions="browser" />

Inside a repeater, the key includes the item's key, so only persist a choice per item when item keys stay with their records.

## Compact section styling

When nesting sections, you may use `compact()` for a more compact styling:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .schema([TextInput::new("requests_per_minute").numeric()])
    .compact(true)
```

<DynamicSetting language="rust" methods="compact()" expressions="browser" />

## Secondary section styling

You may use `secondary()` to give a section a less contrasting background, which suits a section nested inside another section:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Notes")
    .schema([TextInput::new("notes")])
    .secondary(true)
    .compact(true)
```

<DynamicSetting language="rust" methods="secondary()" expressions="browser" />

## Removing the section's container

You may remove the section's card using `contained(false)`. Use `divided()` to draw a line between the components inside the section:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Contact details")
    .contained(false)
    .divided(true)
    .schema([
        TextInput::new("email").email(),
        TextInput::new("phone").tel(),
    ])
```

<DynamicSetting language="rust" methods="contained() divided()" expressions="browser" />

## Inserting actions and other components in the header of a section

You may insert [actions](../actions/overview) and any other schema component (usually [prime components](primes)) into the header of a section by passing them to the `after_header()` method:

```rust
use filament::Schema;
use filament::actions::Action;
use filament::schemas::{Section, Text};

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .after_header(Schema::between((
        "60 requests per minute",
        Action::new("test"),
    )))
    .schema([Text::new("Requests are limited per API key.")])
```

You may [align](../forms/overview#aligning-extra-content) actions, [action groups](../actions/grouping-actions) and other components independently in the header and footer.

## Inserting actions and other components in the footer of a section

You may insert actions and any other schema component into the footer of a section by passing them to the `footer()` method:

```rust
use filament::Schema;
use filament::actions::Action;
use filament::schemas::{Section, Text};

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .schema([Text::new("Requests are limited per API key.")])
    .footer(Schema::end(Action::new("test")))
```

## Inserting components above and below the section

`above_content()` and `below_content()` insert components above and below the section:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Billing")
    .above_content("Invoices are sent on the first of the month.")
    .schema([TextInput::new("billing_email").email()])
    .below_content("Prices exclude tax.")
```

## Adding a label above the section

You may add a label above the section with `label()`, and insert components before and after it with `before_label()` and `after_label()`, which only appear with a label:

```rust
use filament::forms::TextInput;
use filament::schemas::{Section, Text};

Section::new("")
    .label("Shipping address")
    .after_label(Text::new("Optional").badge(true))
    .schema([TextInput::new("street")])
```

<DynamicSetting language="rust" methods="label()" expressions="browser" />

When the label is missing or blank, Filament hides both label slots. Fields in these slots skip validation and submission unless you opt in with `submitted_when_hidden(true)`.

Each of these six positions accepts plain text, an [`HtmlString`](primes#rendering-html), a component, a list of these, a `Schema` or a closure returning any of these. Each position has a remover, such as `without_after_label()`.

The position's name adds a level to the keys and state paths of its fields, so a field named `note` in `after_header()` has the state path `afterHeader.note`. A section with content in any of these positions uses its [key](#setting-a-sections-key) for them.

## Setting a section's key

When a section needs a key, Filament derives it from the fixed heading and state path. For example, `Section::new("Rate limiting").persist_collapsed(true)` uses `rate-limiting::section`, or `rate-limiting::settings::section` with `state_path("settings")`.

You may set the key yourself with `key()`. Do this when the heading is a closure or an expression, when sections with the same heading share a parent, or to keep the same key if the heading changes:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Cart")
    .key("cart")
    .schema([TextInput::new("coupon_code")])
    .collapsible(true)
    .persist_collapsed(true)
```

## Using grid columns within a section

You may use the `columns()` method to create a [grid](layouts#grid-system) within the section:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Address")
    .schema([TextInput::new("city"), TextInput::new("postcode")])
    .columns(2)
```
