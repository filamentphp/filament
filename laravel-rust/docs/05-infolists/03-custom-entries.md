---
title: Custom entries
---

## Introduction

You may build your own entry from a [custom component](../schemas/custom-components). It keeps the component's own props and adds the common entry settings, such as `state()`.

## Creating a custom entry

Pass a [custom component](../schemas/custom-components) to `Entry::custom()` to keep its type, methods, children and slots and add the common entry settings. For example, a `score` entry can send a numeric `maximum` alongside its value:

```rust
use filament::infolists::Entry;
use filament::schemas::CustomComponent;
use serde_json::json;

let score = CustomComponent::new("score", json!({ "maximum": 5 }));

Entry::custom("rating", score)
    .state(4)
```

The component's props callback can read `context.entry_state()` and return `Props` for extra settings that follow expressions. Don't reuse common entry prop names such as `state` and `label`. Register the [matching React renderer](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry) using `EntryProps` and `Entry`.

To give `Score` its own builder, store the result of `Entry::custom()` in a `component: Entry` field and call `filament::entry_builders!(Score)` on your type. This adds the same entry and schema methods as `TextEntry`. In `From<Score> for Component`, call `score.component.props(json!({ "maximum": score.maximum })).into()` to apply the final setting. `props()` replaces the custom props while keeping the common entry settings.
