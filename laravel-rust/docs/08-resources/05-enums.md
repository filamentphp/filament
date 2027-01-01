---
title: Enums
---

## Defining an enum

You can define an order status's label, color, icon and description on the enum itself. Derive `laravel::Enum` and implement only the methods of `filament::HasLabel` you need:

```rust
use filament::{Color, HasLabel, Heroicon};
use laravel::{Enum, lang};
use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Debug, Serialize, Deserialize, Enum)]
pub enum ShippingStatus {
    #[serde(rename = "awaiting_pickup")]
    AwaitingPickup,
    #[serde(rename = "sent")]
    Shipped,
}

impl HasLabel for ShippingStatus {
    fn label(&self) -> String {
        match self {
            Self::AwaitingPickup => lang::get!("Awaiting pickup"),
            Self::Shipped => lang::get!("Shipped"),
        }
    }

    fn color(&self) -> Option<Color> {
        matches!(self, Self::Shipped).then_some(Color::Success)
    }

    fn icon(&self) -> Option<String> {
        matches!(self, Self::Shipped).then(|| Heroicon::Truck.into())
    }

    fn description(&self) -> Option<String> {
        Some(match self {
            Self::AwaitingPickup => lang::get!("Ready for the carrier to collect."),
            Self::Shipped => lang::get!("On its way to the customer."),
        })
    }
}
```

Filament resolves the text in the current request's language. If you omit `label()` or return a blank string, Filament turns the serialized value into readable text, such as “Awaiting pickup” for `awaiting_pickup`.

## Displaying enum values

Give your `Order` model a `status: ShippingStatus` field and define [the record attribute](attributes#defining-attributes) as `OrderAttribute::Status => Attribute::new(Order::status)`. Use `from_attribute()` to show the same green “Shipped” badge with a truck icon in the orders table and on the order's detail page:

```rust
use filament::infolists::TextEntry;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

Table::new()
    .columns([
        TextColumn::from_attribute(OrderAttribute::Status)
            .badge(true),
    ]);

TextEntry::from_attribute(OrderAttribute::Status)
    .badge(true);
```

`AwaitingPickup` uses the default color and no icon. Both components also use the enum's label, color and icon without `badge(true)` and for each value in a list. Sorting, searching and filtering still use the stored value, `sent`.

To show just the icon, use [`IconColumn::from_attribute(OrderAttribute::Status)`](../tables/icon-column) or [`IconEntry::from_attribute(OrderAttribute::Status)`](../infolists/icon-entry). When a text or icon entry previews an enum from a form, use `live(true)` on the field so the server can format the new value.

Use `color()` or `icon()` to override the enum on one component. Use `without_color()` or `without_icon()` to suppress a color or icon:

```rust
use filament::Color;
use filament::tables::{Table, TextColumn};

use crate::attributes::OrderAttribute;

Table::new()
    .columns([
        TextColumn::from_attribute(OrderAttribute::Status)
            .color(Color::Gray)
            .without_icon(),
    ])
```

<DynamicSetting language="rust" methods="badge() color() icon()" expressions="server" />

`format_state_using()` receives the original value. Use it to replace the label without changing the color or icon.

For a `Vec<ShippingStatus>` field or a custom record with string values, set `.options(ShippingStatus::VARIANTS)` on the attribute. Text columns and entries use fixed enum variants, not option callbacks or value-label pairs.

## Using an enum for options

With `laravel::Enum` in scope, pass the variants to `options()` to show their labels and descriptions in a radio, select or select filter, and their labels, colors and icons in toggle buttons:

- [Radio](../forms/radio): `Radio::new("status").options(ShippingStatus::VARIANTS)`
- [Toggle buttons](../forms/toggle-buttons): `ToggleButtons::new("status").options(ShippingStatus::VARIANTS)`
- [Select](../forms/select): `Select::new("status").options(ShippingStatus::VARIANTS)`
- [Select filter](overview#filtering-and-sorting-a-list): `SelectFilter::new("status").options(ShippingStatus::VARIANTS)`

The form submits the chosen variant to a [typed submit handler](../forms/overview#submitting-a-form). The filter matches the variant's stored value.

For translated options, pass the variants directly or return options from a callback. [Browser expressions](../forms/select#changing-the-options-in-the-browser) serialize all their choices when you build the expression, before the request's language may be known.

When you build these components [from an attribute](attributes#building-components-from-attributes), Filament infers the options from the field's type:

```rust
use filament::forms::{Radio, Select, ToggleButtons};
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::attributes::OrderAttribute;

Radio::from_attribute(OrderAttribute::Status);
Select::from_attribute(OrderAttribute::Status);
ToggleButtons::from_attribute(OrderAttribute::Status);

Table::new()
    .filters([SelectFilter::from_attribute(OrderAttribute::Status)]);
```
