---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a Rust type and a React renderer.

## Creating a custom entry

Pass a [custom component](../schemas/custom-components) to `Entry::custom()` to add the resolved value, label and other presentation settings. Store the result in a `component: Entry` field and call `filament::entry_builders!` on your type to give it the same entry and schema methods as `TextEntry`. Add your props in `From<YourType> for Component`:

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

`props()` replaces the custom props while keeping the shared entry settings. A props callback can read the resolved value with `context.entry_state()` rather than resolving it again. Don't reuse shared prop names such as `state` and `label`, which fails the request.

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](../schemas/custom-components#adding-server-methods) as other schema components. Add server methods to the `CustomComponent` before passing it to `Entry::custom()`.
