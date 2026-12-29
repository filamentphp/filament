use std::any::Any;
use std::collections::HashSet;
use std::fmt::{self, Write};
use std::sync::Arc;

use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::{CustomComponent, Node, Responsive, SchemaLayout};
use crate::forms::relative;
use crate::infolists::EntryScope;
use crate::props::{Prop, Props};
use crate::subject::Instance;
use crate::tree::{self, Children, Entry, Mode, Tree};
use crate::{Context, Schema};

/// The read-only items of a [`CustomComponent`]. The component's schema resolves
/// inside each item, with its own subject or collection field scope.
#[derive(Clone)]
pub struct DisplayItems {
    kind: String,
    items: Prop<Vec<DisplayItem>>,
    /// Arranges the items across columns: a count, breakpoints, or a callback that works them
    /// out each render from the items in [`Context::entry_state`]: their JSON subjects, `null`
    /// for other subjects, as a list when their keys are positions and an object otherwise, or
    /// the item keys of a form state preview. A callback's zero count or empty array fails the
    /// render. The component's `columns()` and `gap()` still configure the children inside
    /// each item.
    pub columns: Prop<Responsive<usize>>,
    pub(crate) preview: Option<(String, usize)>,
    /// The name of the entry that displays the items, which scopes their rows.
    pub(crate) name: Option<String>,
}

impl DisplayItems {
    /// Wraps each item's children in a node of the given frontend `kind`. Pass a
    /// list or a callback returning a vector of items with distinct, stable keys.
    #[must_use]
    pub fn new(kind: impl Into<String>, items: impl Into<Prop<Vec<DisplayItem>>>) -> Self {
        Self {
            kind: kind.into(),
            items: items.into(),
            columns: Prop::fixed(Responsive::default()),
            preview: None,
            name: None,
        }
    }

    async fn items(
        &self,
        context: &Context,
    ) -> laravel::Result<(Vec<DisplayItem>, Option<String>)> {
        // Examples preview only a matching collection. Never call an item source
        // or read a subject to manufacture a display row.
        let (items, items_from) = if let Some(fields) = &context.entry_scope.local_items {
            let Some((name, limit)) = &self.preview else {
                return Err(laravel::Error::msg("a local preview needs a fixed source"));
            };
            let path = relative(context.container_levels(), &[], name);
            if !context.entry_scope.from_state || fields.get(&path).is_none_or(|max| max > limit) {
                return Err(laravel::Error::msg(
                    "a local preview needs a matching collection and item limit",
                ));
            }
            (DisplayItem::from_state(context, name, *limit)?, Some(path))
        } else {
            (self.items.resolve(context).await?, None)
        };
        let mut seen = HashSet::with_capacity(items.len());
        if items.iter().any(|item| !seen.insert(&item.key)) {
            return Err(laravel::Error::msg("display item keys must be unique"));
        }
        Ok((items, items_from))
    }

    pub(crate) async fn render(
        &self,
        component: &CustomComponent,
        entry: &Entry,
        context: &Context,
        mut nodes: Vec<Node>,
    ) -> laravel::Result<(Props, Vec<Node>, SchemaLayout, Option<String>)> {
        let (items, items_from) = self.items(context).await?;

        // The owner's settings and `columns` read the collection, as in Laravel PHP.
        let mut collection_context = context.clone();
        collection_context.entry_state = Some(Arc::new(collection(&items)));
        let mut props = component.props.resolve(collection_context.clone()).await?;
        props
            .entry_state
            .clone_from(&collection_context.entry_state);

        if let Some(schema) = component.schema.value() {
            component.validate_item_schema(schema.components.len(), Some(&props.values))?;
        }

        let grid = if let Some(grid) = self.columns.value() {
            grid.clone()
        } else {
            let grid = self.columns.resolve(&collection_context).await?;
            if !grid.is_valid() {
                return Err(laravel::Error::msg(
                    "an item grid callback must return at least one breakpoint and positive column counts",
                ));
            }
            grid
        };

        let (keys, prefix) = row_keys(component, entry);
        let length = positional_length(&items);
        nodes.reserve(items.len());
        for (index, item) in items.into_iter().enumerate() {
            let identity = row_identity(&item, length);
            let mut inside = item.context(context, index);
            let schema = component.schema.resolve(&inside).await?;
            if entry.dynamic {
                component.validate_item_schema(schema.components.len(), Some(&props.values))?;
            }
            let tree = row_tree(&keys, &prefix, &identity, &inside, &schema, context).await?;
            let children = tree
                .render_all(&tree.roots, &inside, inside.state())
                .await?;
            inside
                .entry_state
                .clone_from(&collection_context.entry_state);
            nodes.push(Node {
                kind: self.kind.clone(),
                key: Some(tree.root_keys.join(".")),
                schema: children,
                schema_layout: schema
                    .layout
                    .with_overrides(&component.layout, &inside, inside.state())
                    .await?,
                ..Node::default()
            });
        }
        let mut layout = SchemaLayout::default();
        if !grid.is_default() {
            layout.columns = Some(json!(grid));
        }
        Ok((props, nodes, layout, items_from))
    }

    /// Resolves only the rows among `rows`, by the identity in their keys, for a request that
    /// loads components inside them. Rows whose items changed identity are left out.
    pub(crate) async fn rows(
        &self,
        component: &CustomComponent,
        entry: &Entry,
        context: &Context,
        rows: &HashSet<&str>,
    ) -> laravel::Result<Vec<(String, Context, Tree)>> {
        let (items, _) = self.items(context).await?;
        let (keys, prefix) = row_keys(component, entry);
        let length = positional_length(&items);
        let mut resolved = Vec::new();
        for (index, item) in items.into_iter().enumerate() {
            let identity = row_identity(&item, length);
            if !rows.contains(identity.as_str()) {
                continue;
            }
            let inside = item.context(context, index);
            let schema = component.schema.resolve(&inside).await?;
            if entry.dynamic {
                component.validate_item_schema(schema.components.len(), None)?;
            }
            let tree = row_tree(&keys, &prefix, &identity, &inside, &schema, context).await?;
            resolved.push((identity, inside, tree));
        }
        Ok(resolved)
    }
}

/// Only use the list length as a fallback when the item has no ID, so appending a row
/// doesn't invalidate the other records' pending reads.
fn row_identity(item: &DisplayItem, length: Option<usize>) -> String {
    let id = match &item.source {
        Source::Subject(subject) => subject
            .downcast_ref::<Value>()
            .and_then(|value| value.get("id")),
        Source::State(_) => None,
    };
    let source = match (id, length) {
        (Some(id @ (Value::String(_) | Value::Number(_) | Value::Bool(_))), _) => {
            format!("{}\0{id}", item.key)
        }
        (_, Some(length)) => format!("{}\0\0{length}", item.key),
        _ => format!("{}\0", item.key),
    };
    let mut identity = String::with_capacity(48);
    hex(&mut identity, &Sha256::digest(source)[..24]);
    identity
}

/// The number of items when their keys are their positions.
fn positional_length(items: &[DisplayItem]) -> Option<usize> {
    items
        .iter()
        .enumerate()
        .all(|(index, item)| item.key == index.to_string())
        .then_some(items.len())
}

async fn row_tree(
    keys: &[String],
    prefix: &str,
    identity: &str,
    inside: &Context,
    schema: &Schema,
    context: &Context,
) -> laravel::Result<Tree> {
    let mut keys = keys.to_vec();
    keys.push(format!("{prefix}{identity}"));
    let tree = tree::resolve(
        Children::new(&[], schema, &inside.entry_scope, false),
        &keys,
        inside.container_levels(),
        Mode::Live {
            context: inside,
            state: inside.state(),
            discover_hidden_schemas: false,
            schemas_hidden: false,
        },
    )
    .await?;
    if context.requires_read_only
        && tree
            .roots
            .iter()
            .any(|&index| !tree.read_only_subtree(index))
    {
        return Err(laravel::Error::msg(
            "automatic refresh requires read-only display items",
        ));
    }
    Ok(tree)
}

/// The key levels around the rows and the start of each row's own level, which its item's
/// identity completes. Object keys can contain dots, slashes and private identifiers, so the
/// selector stays server-side, and even unkeyed siblings are scoped independently.
pub(crate) fn row_keys(component: &CustomComponent, entry: &Entry) -> (Vec<String>, String) {
    // A schema callback can put another collection at the same location.
    let owner = match &entry.key {
        Some(key) => format!("key:{key}"),
        None => format!(
            "location:{}:{}:{}",
            entry.location,
            component.kind,
            component
                .display_items
                .as_ref()
                .and_then(|items| items.name.as_deref())
                .unwrap_or_default()
        ),
    };
    let mut keys = entry.keys.clone();
    if let Some(key) = component.key.as_ref().filter(|key| !key.is_empty()) {
        keys.push(key.clone());
    }
    let mut prefix = "display-".to_owned();
    hex(&mut prefix, &Sha256::digest(owner)[..8]);
    (keys, prefix)
}

fn hex(text: &mut String, bytes: &[u8]) {
    for byte in bytes {
        write!(text, "{byte:02x}").expect("writing to a string");
    }
}

impl fmt::Debug for DisplayItems {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DisplayItems")
            .field("kind", &self.kind)
            .field("items", &self.items)
            .field("columns", &self.columns)
            .finish_non_exhaustive()
    }
}

/// A keyed, server-side scope. Only the rendered children reach the browser,
/// not the raw item key or subject.
#[derive(Clone, Debug)]
pub struct DisplayItem {
    key: String,
    source: Source,
}

impl DisplayItem {
    /// Makes `subject` the subject for the schema and its children.
    #[must_use]
    pub fn new(key: impl Into<String>, subject: impl Send + Sync + 'static) -> Self {
        Self::from_shared(key, Arc::new(subject))
    }

    /// Uses an existing shared subject without copying it.
    #[must_use]
    pub fn from_shared(key: impl Into<String>, subject: Arc<dyn Any + Send + Sync>) -> Self {
        Self {
            key: key.into(),
            source: Source::Subject(subject),
        }
    }

    /// Previews a browser-visible collection field. Entries read the declared fields
    /// inside each item, never the raw record or its identity metadata.
    ///
    /// # Errors
    /// Returns an error if there are more than `limit` items.
    pub fn from_state(context: &Context, path: &str, limit: usize) -> laravel::Result<Vec<Self>> {
        let keys = context.entry_items_at(path, limit);
        if keys.len() > limit {
            return Err(laravel::Error::msg(format!(
                "a display collection exceeds its limit of {limit} items"
            )));
        }
        let mut levels = context.container_levels().to_vec();
        if let Some(absolute) = path.strip_prefix('/') {
            levels = vec![absolute.to_owned()];
        } else {
            let mut path = path;
            while let Some(rest) = path.strip_prefix("../") {
                levels.pop();
                path = rest;
            }
            levels.push(path.to_owned());
        }
        let levels: Arc<[String]> = levels.into();
        Ok(keys
            .into_iter()
            .map(|key| Self {
                key,
                source: Source::State(Arc::clone(&levels)),
            })
            .collect())
    }

    fn context(self, context: &Context, index: usize) -> Context {
        let mut inside = match self.source {
            Source::Subject(record) => context
                .for_instance(record.as_ref().type_id(), Some(record))
                .with_entry_scope(&EntryScope::default()),
            Source::State(levels) => {
                let mut levels = levels.to_vec();
                levels.push(self.key.clone());
                let mut inside = context.at(&levels);
                inside.entry_scope.from_state = true;
                inside
            }
        }
        .with_item(&self.key, index);
        inside.entry_scope.inline_label = context.entry_scope.inline_label;
        inside.entry_scope.display_only = true;
        inside
    }
}

impl From<Vec<DisplayItem>> for Prop<Vec<DisplayItem>> {
    fn from(items: Vec<DisplayItem>) -> Self {
        Self::fixed(items)
    }
}

impl<const N: usize> From<[DisplayItem; N]> for Prop<Vec<DisplayItem>> {
    fn from(items: [DisplayItem; N]) -> Self {
        Self::fixed(items.into())
    }
}

#[derive(Clone, Debug)]
enum Source {
    Subject(Instance),
    State(Arc<[String]>),
}

/// The items as a `columns` callback reads them from [`Context::entry_state`].
fn collection(items: &[DisplayItem]) -> Value {
    if items
        .iter()
        .any(|item| matches!(item.source, Source::State(_)))
    {
        return items
            .iter()
            .map(|item| Value::String(item.key.clone()))
            .collect();
    }

    let value = |item: &DisplayItem| match &item.source {
        Source::Subject(subject) => subject
            .downcast_ref::<Value>()
            .cloned()
            .unwrap_or(Value::Null),
        Source::State(_) => Value::Null,
    };
    if items
        .iter()
        .enumerate()
        .all(|(index, item)| item.key == index.to_string())
    {
        items.iter().map(value).collect()
    } else {
        items
            .iter()
            .map(|item| (item.key.clone(), value(item)))
            .collect::<Map<String, Value>>()
            .into()
    }
}
