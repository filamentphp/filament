---
title: Key-value entry
---

## Introduction

`KeyValueEntry` displays named values, such as metadata or product details, as a table of keys and values:

```rust
use filament::Schema;
use filament::infolists::KeyValueEntry;
use serde_json::json;

Schema::new([KeyValueEntry::new("meta")])
    .subject(json!({ "meta": {
        "description": "Filament is a collection of Laravel packages",
        "og:type": "website",
        "og:site_name": "Filament"
    } }))
```

The state may be a JSON object of keys and values, or a list of rows with `key` and `value`, such as `[{ "key": "og:type", "value": "website" }]`. Rows display in the order you give them. A list of plain values uses each position, starting at 0, as its key.

Keys and values display as plain text. `0` and `false` display as they are, a `null` value displays as an empty cell, and a nested object or list displays as JSON. Any other state, such as a string, fails the render.

## Customizing the column labels

The key column is labelled "Key" and the value column "Value". You may change them with `key_label()` and `value_label()`:

```rust
use filament::infolists::KeyValueEntry;

KeyValueEntry::new("meta")
    .key_label("Property name")
    .value_label("Property value")
```

<DynamicSetting language="rust" methods="key_label() value_label()" expressions="browser" />

## Displaying a placeholder

An entry without values shows "No entries". You may change it with `placeholder()`, or use `default()` to display other values instead:

```rust
use filament::infolists::KeyValueEntry;

KeyValueEntry::new("meta")
    .placeholder("No metadata")
```

The entry also supports the [shared entry settings](overview#presenting-the-value), such as `label()`, `url()`, `tooltip()` and `action()`, which apply to the whole table.

## Creating a custom key-value entry

Use `KeyValueEntry::custom()` to keep the normalized rows and column labels with your own [custom entry renderer](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry):

```rust
use filament::infolists::KeyValueEntry;
use filament::schemas::CustomComponent;

KeyValueEntry::custom("meta", CustomComponent::new("product-details", ()))
    .key_label("Property")
    .value_label("Setting")
```
