---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a Rust type and a React renderer.

## Creating a custom entry

Pass a [custom component](../schemas/custom-components) to `Entry::custom()` to add the resolved value, label and other presentation settings, and store the result in a `component: Entry` field. `filament::entry_builders!` gives your type the entry and schema methods of `TextEntry`, and `From<YourType> for Component` adds your props:

```rust
use filament::infolists::Entry;
use filament::schemas::{Component, CustomComponent};
use serde_json::json;

struct Score {
    component: Entry,
    maximum: u8,
}

filament::entry_builders!(Score);

impl Score {
    fn new(path: &str) -> Self {
        Self {
            component: Entry::custom(path, CustomComponent::new("score", ())),
            maximum: 10,
        }
    }

    fn maximum(mut self, maximum: u8) -> Self {
        self.maximum = maximum;
        self
    }
}

impl From<Score> for Component {
    fn from(score: Score) -> Self {
        score.component
            .props(json!({ "maximum": score.maximum }))
            .into()
    }
}

Score::new("rating")
    .state(4)
    .maximum(5)
```

`props()` replaces the custom props but keeps the shared entry settings, and reusing a shared name such as `state` or `label` fails the request. A props callback can read the value with `context.entry_state()` instead of resolving it again.

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](../schemas/custom-components#adding-server-methods) as other schema components. Add server methods to the `CustomComponent` before passing it to `Entry::custom()`.

To build the entry from a [record attribute](../resources/attributes), pass the variant to `Entry::custom_from_attribute()` instead of a path, such as `Entry::custom_from_attribute(OrderAttribute::Total, CustomComponent::new("score", ()))`. The entry selects the attribute's field name and gets its label, and `attribute_case()` returns the attribute.

## Reusing text formatting

Use `TextEntry::custom()` instead of `Entry::custom()` to reuse [formatting and relationship summaries](text-entry). Pass the props to the [React `TextEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-text-formatting):

```rust
use filament::infolists::TextEntry;
use filament::schemas::CustomComponent;

TextEntry::custom("subtotal", CustomComponent::new("subtotal", ()))
    .sum("orders", "total")
    .money("EUR")
```

## Reusing icon settings

Use [`IconEntry::custom()`](icon-entry) to reuse its boolean icons, colors and sizes. Pass the props to the [React `IconEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-icon-settings).

## Reusing color swatches

Use [`ColorEntry::custom()`](color-entry) to reuse its palette and copy settings. Pass the props to the [React `ColorEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-color-swatches).

## Reusing image settings

Use [`ImageEntry::custom()`](image-entry) to reuse its storage, stacking and limits:

```rust
use filament::infolists::ImageEntry;
use filament::schemas::CustomComponent;

ImageEntry::custom("photos", CustomComponent::new("gallery", ()))
    .disk("s3")
    .limit(6)
```

To show images from another source, such as a media library, return their absolute `https://` URLs from `state()`, which skip the disk.

Pass the props to the [React `ImageEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-image-settings).
