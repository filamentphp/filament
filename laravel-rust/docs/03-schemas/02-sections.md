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

Sections use an `h2` heading by default. You may choose `HeadingLevel::H1` through `HeadingLevel::H6` to match the page's document outline:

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

Aside sections don't collapse. Collapsing only hides content. Its fields still fill, validate and submit, so protect sensitive data with authorization instead.

### Persisting collapsed sections in the user's browser

You can remember whether the user collapsed a section in local storage using the `persist_collapsed()` method, so it stays that way when they reload the page. The section needs a `key()`, which identifies it within the panel and page:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Cart")
    .key("cart")
    .schema([TextInput::new("coupon_code")])
    .collapsible(true)
    .persist_collapsed(true)
```

<DynamicSetting language="rust" methods="persist_collapsed()" expressions="browser" />

Inside a repeater, the key includes the item's key, so only persist a choice per item when item keys stay with their records.

## Compact section styling

When nesting sections, you can use a more compact styling:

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

By default, sections have a contrasting background color, which makes them stand out against a gray background. Secondary styling gives the section a less contrasting background, which suits a section nested inside another section:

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

You may insert [actions](../06-actions/01-overview.md) and any other schema component (usually [prime components](03-primes.md)) into the header of a section by passing them to the `after_header()` method:

```rust
use filament::actions::Action;
use filament::schemas::{Section, Text};

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .after_header([Action::new("test")])
    .schema([Text::new("Requests are limited per API key.")])
```

## Inserting actions and other components in the footer of a section

You may insert actions and any other schema component into the footer of a section by passing them to the `footer()` method:

```rust
use filament::actions::Action;
use filament::schemas::{Section, Text};

Section::new("Rate limiting")
    .description("Prevent abuse by limiting the number of requests per period")
    .schema([Text::new("Requests are limited per API key.")])
    .footer([Action::new("test")])
```

## Inserting components above and below the section

`above_content()` and `below_content()` insert components above and below the section:

```rust
use filament::forms::TextInput;
use filament::schemas::{Section, Text};

Section::new("Billing")
    .above_content([Text::new("Invoices are sent on the first of the month.")])
    .schema([TextInput::new("billing_email").email()])
    .below_content([Text::new("Prices exclude tax.")])
```

## Adding a label above the section

You may add a label above the section with `label()`, and insert components before and after it with `before_label()` and `after_label()`, which only appear with a label:

```rust
use filament::forms::TextInput;
use filament::schemas::{Section, Text};

Section::new("")
    .label("Shipping address")
    .after_label([Text::new("Optional").badge(true)])
    .schema([TextInput::new("street")])
```

<DynamicSetting language="rust" methods="label()" expressions="browser" />

Each of these positions accepts components, a `Schema` or a callback returning either. Calling the method again replaces that position. Each position has a remover named after it, such as `without_after_label()`, which removes it. The position's name adds a level to the keys and state paths of its fields, so a field named `note` in `after_header()` has the state path `afterHeader.note`. Give sections distinct keys when they share a parent.

## Using grid columns within a section

You may use the `columns()` method to create a [grid](01-overview.md) within the section:

```rust
use filament::forms::TextInput;
use filament::schemas::Section;

Section::new("Address")
    .schema([TextInput::new("city"), TextInput::new("postcode")])
    .columns(2)
```
