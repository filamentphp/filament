---
title: Timeline
---

## Showing activity

Add a `Timeline` to a page or modal schema. Pass one or more sources to `sources()`. Filament shows the newest entries first, breaking ties by source key and then entry ID.

To show changes to a saved record, use the [record history](record-history) source. Its source key for [links to entries](../../../ui/docs/02-pages-and-schemas.md#rendering-a-timeline) is `history`.

The default component key is `timeline`. Use `key("projectActivity")` to distinguish two timelines in the same schema.

## Defining a source

Implement `TimelineSource` to return a page of entries. Application sources use the `text` renderer, which displays `data.text` as plain text. For example, you can show a service announcement to viewers of the current project:

```rust
use filament::Context;
use filament::forms::BoxFuture;
use filament::schemas::{Timeline, TimelineEntry, TimelinePage, TimelineSource};
use serde_json::Map;

use crate::models::{Project, ProjectPolicy};

#[derive(Debug)]
struct Announcements;

impl TimelineSource for Announcements {
    fn key(&self) -> &str {
        "announcements"
    }

    fn kind(&self) -> &str {
        "text"
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        _cursor: Option<&'a str>,
        _focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            let Some(project) = context.subject::<Project>()? else {
                return Ok(None);
            };

            if !context.request().can(ProjectPolicy::view, &*project).await? {
                return Ok(None);
            }

            Ok(Some(TimelinePage {
                entries: vec![TimelineEntry {
                    id: "exports".to_owned(),
                    occurred_at: "2026-01-02T09:00:00.000000Z".to_owned(),
                    data: Map::from_iter([("text".to_owned(), "Project exports are available.".into())]),
                }],
                ..TimelinePage::default()
            }))
        })
    }
}

Timeline::new()
    .sources([Announcements])
```

Each source must check the current viewer's access to its [subject](../forms/subjects) and every value it returns. Return `Ok(None)` to omit a source or `Ok(Some(TimelinePage::default()))` to show an empty one.

Give each source a unique nonempty key without colons. Use a stable string ID within each source and UTC timestamps with six fractional digits and a trailing `Z`. To mix source types, pass a `Vec<Box<dyn TimelineSource>>` to `sources()`.

## Loading older entries

Set `next_cursor` to `Some(cursor)` when more entries are available. Filament passes each source its own cursor when the viewer requests older activity. A link to an entry passes its ID as `focus` only to that source. Treat both as untrusted input and look up entries only within the viewer's current scope.

If the record or the viewer's access can change between requests, set `props["scope"]` to a stable string identifying that scope. When it changes, Filament discards previously loaded entries and requests the first page again.

## Adding server methods

Return a `BTreeMap<String, Method>` from `methods()` using `Method::new()` for reads and `Method::write()` for writes. A method named `read` on `announcements` is called as `announcements:read` on the timeline. Authorize each [component method](custom-components#adding-server-methods) separately, even when the source is omitted.

Disabling a timeline or a surrounding component blocks writes but still allows reads.
