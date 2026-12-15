use std::any::Any;
use std::collections::HashSet;
use std::fmt::{self, Write};
use std::sync::Arc;

use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

use super::{CustomComponent, Node, Responsive, SchemaLayout};
use crate::Context;
use crate::forms::relative;
use crate::infolists::EntryScope;
use crate::props::{Prop, Props};
use crate::subject::Instance;
use crate::tree::{self, Children, Entry, Mode};

type Validator = dyn Fn(usize, Option<&Map<String, Value>>) -> laravel::Result<()> + Send + Sync;

/// The read-only items of a [`CustomComponent`]. The component's schema resolves
/// inside each item, with its own subject or collection field scope.
#[derive(Clone)]
pub struct DisplayItems {
    kind: String,
    items: Prop<Vec<DisplayItem>>,
    grid: Responsive<usize>,
    validator: Option<Arc<Validator>>,
    pub(crate) preview: Option<(String, usize)>,
}

impl DisplayItems {
    /// Wraps each item's children in a node of the given frontend `kind`. Pass a
    /// list or a callback returning a vector of items with distinct, stable keys.
    #[must_use]
    pub fn new(kind: impl Into<String>, items: impl Into<Prop<Vec<DisplayItem>>>) -> Self {
        Self {
            kind: kind.into(),
            items: items.into(),
            grid: Responsive::default(),
            validator: None,
            preview: None,
        }
    }

    /// Arranges the items across columns. The component's `columns()` and `gap()`
    /// still configure the children inside each item.
    #[must_use]
    pub fn grid(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.grid = columns.into();
        self
    }

    /// Checks the immediate child count, including hidden children. Fixed schemas are
    /// checked without props at startup. Rendering supplies the owner's resolved
    /// props, once for a fixed schema or for each dynamically resolved schema.
    #[must_use]
    pub fn validate_schema_using(
        mut self,
        validate: impl Fn(usize, Option<&Map<String, Value>>) -> laravel::Result<()>
        + Send
        + Sync
        + 'static,
    ) -> Self {
        self.validator = Some(Arc::new(validate));
        self
    }

    pub(crate) fn validate_schema(
        &self,
        count: usize,
        props: Option<&Map<String, Value>>,
    ) -> laravel::Result<()> {
        if let Some(validate) = &self.validator {
            validate(count, props)?;
        }
        Ok(())
    }

    pub(crate) async fn render(
        &self,
        component: &CustomComponent,
        entry: &Entry,
        context: &Context,
        props: Props,
        mut nodes: Vec<Node>,
    ) -> laravel::Result<(Props, Vec<Node>, SchemaLayout, Option<String>)> {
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

        if let Some(schema) = component.schema.value() {
            self.validate_schema(schema.components.len(), Some(&props.values))?;
        }

        let owner = match &entry.key {
            Some(key) => format!("key:{key}"),
            None => format!("location:{}", entry.location),
        };
        let mut keys = entry.keys.clone();
        if let Some(key) = component.key.as_ref().filter(|key| !key.is_empty()) {
            keys.push(key.clone());
        }
        nodes.reserve(items.len());
        for (index, item) in items.into_iter().enumerate() {
            // Object keys can contain dots, slashes and private identifiers. Keep the
            // selector server-side and scope even unkeyed siblings independently.
            let mut segment = "display-".to_owned();
            for byte in Sha256::digest(format!("{}:{owner}{}", owner.len(), item.key)) {
                write!(segment, "{byte:02x}").expect("writing to a string");
            }
            keys.push(segment);
            let inside = item.context(context, index);
            let schema = component.schema.resolve(&inside).await?;
            if entry.dynamic {
                self.validate_schema(schema.components.len(), Some(&props.values))?;
            }
            let tree = tree::resolve(
                Children::new(&[], &schema, &inside.entry_scope, false),
                &keys,
                inside.container_levels(),
                Mode::Live {
                    context: &inside,
                    state: inside.state(),
                    discover_hidden_schemas: false,
                    schemas_hidden: false,
                },
            )
            .await?;
            nodes.push(Node {
                kind: self.kind.clone(),
                key: Some(keys.join(".")),
                hidden: false,
                hidden_when: None,
                items_from: None,
                props: Map::new(),
                expressions: Map::new(),
                surfaces: Map::new(),
                schema: tree
                    .render_all(&tree.roots, &inside, inside.state())
                    .await?,
                schema_layout: schema
                    .layout
                    .with_overrides(component.columns.as_ref(), component.spacing),
                column_span: Responsive::default(),
            });
            keys.pop();
        }
        Ok((
            props,
            nodes,
            SchemaLayout::default()
                .with_overrides(Some(&self.grid), crate::schemas::Spacing::default()),
            items_from,
        ))
    }
}

impl fmt::Debug for DisplayItems {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DisplayItems")
            .field("kind", &self.kind)
            .field("items", &self.items)
            .field("grid", &self.grid)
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
