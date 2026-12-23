use std::collections::BTreeMap;

use filament::forms::BoxFuture;
use filament::schemas::{Method, Timeline, TimelineEntry, TimelinePage, TimelineSource};
use filament::{Context, Page};
use serde::de::IgnoredAny;
use serde_json::Map;

#[derive(Debug)]
struct Source(&'static str);

impl TimelineSource for Source {
    fn key(&self) -> &str {
        self.0
    }

    fn kind(&self) -> &'static str {
        "text"
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let key = self.0;
        BTreeMap::from([(
            "post".to_owned(),
            Method::write(move |_, _: IgnoredAny| async move { Ok(key) }),
        )])
    }

    fn page<'a>(
        &'a self,
        _: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            if self.0 == "private" {
                return Ok(None);
            }

            let older = cursor == Some("older") || focus == Some("1");
            let id = if older { "1" } else { "2" };
            Ok(Some(TimelinePage {
                entries: vec![TimelineEntry {
                    id: id.to_owned(),
                    occurred_at: format!("2026-01-0{id}T00:00:00.000000Z"),
                    data: Map::from_iter([("text".to_owned(), self.0.into())]),
                }],
                next_cursor: (!older).then(|| "older".to_owned()),
                props: Map::from_iter([("label".to_owned(), self.0.into())]),
            }))
        })
    }
}

pub(super) fn page() -> Page {
    Page::new("timeline").content([Timeline::new().sources([
        Source("updates"),
        Source("private"),
        Source("notes"),
    ])])
}
