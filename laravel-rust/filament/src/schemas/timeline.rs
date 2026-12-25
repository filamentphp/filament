use std::collections::{BTreeMap, HashSet};
use std::fmt::Debug;
use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::{Component, CustomComponent, InvalidArguments, Method, Modal};
use crate::Context;
#[cfg(feature = "database")]
use crate::database_notifications::Resolver;
use crate::forms::BoxFuture;
#[cfg(feature = "database")]
use crate::notifications::Notification;

/// Displays entries from independently paginated sources in chronological order.
#[derive(Clone, Debug)]
pub struct Timeline {
    component: CustomComponent,
    sources: Arc<[Box<dyn TimelineSource>]>,
}

crate::component_builders!(Timeline);

impl Timeline {
    /// Creates an empty timeline with the key `timeline`.
    #[must_use]
    pub fn new() -> Self {
        let mut component = CustomComponent::new("timeline", ()).key("timeline");
        component.renders_disabled_state = true;
        Self {
            component,
            sources: Arc::default(),
        }
    }

    /// Replaces all sources. Use `Box<dyn TimelineSource>` to mix source types.
    #[must_use]
    pub fn sources(
        mut self,
        sources: impl IntoIterator<Item = impl Into<Box<dyn TimelineSource>>>,
    ) -> Self {
        self.sources = sources.into_iter().map(Into::into).collect();
        self
    }
}

impl Default for Timeline {
    fn default() -> Self {
        Self::new()
    }
}

impl From<Timeline> for Component {
    fn from(timeline: Timeline) -> Self {
        let Timeline {
            mut component,
            sources,
        } = timeline;
        component.assert_leaf(&[]);

        let mut keys = HashSet::new();
        for source in &*sources {
            let key = source.key();
            if key.trim().is_empty() || key.contains(':') || !keys.insert(key) {
                return component
                    .validate_using(|_| {
                        Err(vec![
                            "timeline sources need unique, nonempty keys without colons".to_owned(),
                        ])
                    })
                    .into();
            }
            for (name, method) in source.methods() {
                component.methods.insert(format!("{key}:{name}"), method);
            }
            for (name, modal) in source.surfaces() {
                if component.surfaces.contains(&name) {
                    return component
                        .validate_using(move |_| {
                            Err(vec![format!(
                                "timeline surface [{name}] is already registered"
                            )])
                        })
                        .into();
                }
                component.surfaces.set(name, Some(modal));
            }
        }

        #[cfg(feature = "database")]
        {
            let sources = Arc::clone(&sources);
            component.database_notification =
                Some(Resolver(Arc::new(move |context, key, reference| {
                    let sources = Arc::clone(&sources);
                    Box::pin(async move {
                        let Some(source) = sources.iter().find(|source| source.key() == key) else {
                            return Ok(None);
                        };
                        source
                            .resolve_database_notification(&context, &reference)
                            .await
                    })
                })));
        }

        let initial = Arc::clone(&sources);
        component
            .props(move |context: Context| {
                page(Arc::clone(&initial), context, Arguments::default())
            })
            .method("getTimeline", move |context, arguments| {
                page(Arc::clone(&sources), context, arguments)
            })
            .into()
    }
}

/// A source must authorize its page and each method independently for the current request.
pub trait TimelineSource: Debug + Send + Sync + 'static {
    /// A stable, nonempty key unique within this timeline, without colons.
    fn key(&self) -> &str;

    /// The renderer type, such as `text`.
    fn kind(&self) -> &str;

    /// Returns only visible entries, or `None` if the source is unavailable. Both arguments
    /// from the browser are untrusted, including the ID of a focused entry.
    fn page<'a>(
        &'a self,
        context: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>>;

    /// Reading and writing methods, addressed as `sourceKey:methodName`.
    fn methods(&self) -> BTreeMap<String, Method> {
        BTreeMap::new()
    }

    /// Dialogs the timeline offers for this source's entries, by surface name.
    #[doc(hidden)]
    fn surfaces(&self) -> BTreeMap<String, Modal> {
        BTreeMap::new()
    }

    /// Resolves a stored reference only while the recipient can still access the entry.
    #[doc(hidden)]
    #[cfg(feature = "database")]
    fn resolve_database_notification<'a>(
        &'a self,
        _context: &'a Context,
        _reference: &'a Value,
    ) -> BoxFuture<'a, Option<Notification>> {
        Box::pin(std::future::ready(Ok(None)))
    }
}

impl<T: TimelineSource> From<T> for Box<dyn TimelineSource> {
    fn from(source: T) -> Self {
        Box::new(source)
    }
}

/// One visible page from a source.
#[derive(Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct TimelinePage {
    /// Entries visible to the current user.
    pub entries: Vec<TimelineEntry>,
    /// Opaque cursor for older entries, or `None` at the end.
    pub next_cursor: Option<String>,
    /// Source-specific renderer props.
    pub props: Map<String, Value>,
}

/// An entry identified within its source.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct TimelineEntry {
    /// Stable ID unique within this source.
    pub id: String,
    /// UTC ISO 8601 timestamp with six fractional digits and a trailing `Z`.
    pub occurred_at: String,
    /// Renderer data, such as `text` for a text entry.
    pub data: Map<String, Value>,
}

#[derive(Default, Deserialize)]
struct Arguments {
    cursors: Option<BTreeMap<String, String>>,
    focus: Option<Map<String, Value>>,
}

#[derive(Serialize)]
struct TimelineProps {
    sources: Vec<SourcePage>,
}

#[derive(Serialize)]
struct SourcePage {
    key: String,
    #[serde(rename = "type")]
    kind: String,
    #[serde(flatten)]
    page: TimelinePage,
}

async fn page(
    sources: Arc<[Box<dyn TimelineSource>]>,
    context: Context,
    arguments: Arguments,
) -> laravel::Result<TimelineProps> {
    let focus = match &arguments.focus {
        None => None,
        Some(focus) => match (focus.get("source"), focus.get("id")) {
            (Some(Value::String(source)), Some(Value::String(id))) => {
                Some((source.as_str(), id.as_str()))
            }
            _ => return Err(InvalidArguments("The arguments are invalid.").error(&context)),
        },
    };
    let cursors = arguments.cursors.unwrap_or_default();
    let mut pages = Vec::new();
    for source in &*sources {
        let key = source.key();
        let cursor = cursors.get(key).map(String::as_str);
        let id = focus.filter(|(name, _)| *name == key).map(|(_, id)| id);
        if let Some(page) = source.page(&context, cursor, id).await? {
            pages.push(SourcePage {
                key: key.to_owned(),
                kind: source.kind().to_owned(),
                page,
            });
        }
    }
    Ok(TimelineProps { sources: pages })
}
