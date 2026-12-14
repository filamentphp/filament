use std::fmt::Write;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

use super::{EntryScope, Presentation, TableColumn, subject_value};
use crate::forms::{DEFAULT_ITEM_LIMIT, Limit};
use crate::props::{Prop, Props};
use crate::schemas::{Component, CustomComponent, Node, Responsive, SchemaLayout};
use crate::subject::Instance;
use crate::tree::{self, Children, Entry, Mode};
use crate::{Context, Schema};

/// Displays one read-only schema per item without registering fields. Use
/// [`Repeater`](crate::forms::Repeater) for an editable collection instead.
#[derive(Clone, Debug)]
pub struct RepeatableEntry {
    component: CustomComponent,
    settings: Repeatable,
}

crate::component_builders!(@display RepeatableEntry);

impl RepeatableEntry {
    /// Selects a JSON list or keyed object, or a visible repeater in a form preview.
    /// The path supplies the default label but doesn't register a component key.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<String>) -> Self {
        Self {
            component: CustomComponent::new("repeatable-entry", ()),
            settings: Repeatable {
                presentation: Presentation::new(path.into()),
                state: None,
                default: Prop::fixed(Value::Null.into()),
                contained: true.into(),
                grid: Responsive::default(),
                table: Prop::fixed(Vec::new()),
                item_limit: DEFAULT_ITEM_LIMIT.into(),
            },
        }
    }

    /// Overrides the schema's source. Pass JSON, a vector or array of native records,
    /// or a server callback returning one of these. Each record becomes the item subject.
    #[must_use]
    pub fn state<Kind>(mut self, state: impl Into<RepeatableState<Kind>>) -> Self {
        self.settings.state = Some(state.into().0);
        self
    }

    /// Takes the same inputs as [`Self::state`], used only for missing, null or empty collections.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl Into<RepeatableState<Kind>>) -> Self {
        self.settings.default = value.into().0;
        self
    }

    /// Sets the label. Blank text falls back to the last path segment.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.settings.presentation.label(label.into());
        self
    }

    /// Visually hides the collection's label while keeping its accessible name.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.settings.presentation.hidden_label = hidden.into();
        self
    }

    /// Overrides whether the inherited label position is beside the collection.
    #[must_use]
    pub fn inline_label(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.settings.presentation.inline_label = Some(inline.into());
        self
    }

    /// Shows a hint when the collection has no items.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.settings.presentation.placeholder = placeholder.into();
        self
    }

    /// Whether each item has a container, by default `true`.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.settings.contained = contained.into();
        self
    }

    /// Arranges items across columns. Use `columns()` for columns within each item.
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn grid(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.settings.grid = columns.into();
        self
    }

    /// Displays a table with one column per immediate child. An empty list clears the table.
    #[must_use]
    pub fn table(mut self, columns: impl Into<Prop<Vec<TableColumn>>>) -> Self {
        self.settings.table = columns.into();
        self
    }

    /// Rejects larger collections before rendering any item. Defaults to 100 per entry.
    #[must_use]
    pub fn item_limit(mut self, limit: impl Into<Limit>) -> Self {
        self.settings.item_limit = limit.into();
        self
    }
}

impl From<RepeatableEntry> for Component {
    fn from(mut entry: RepeatableEntry) -> Self {
        entry.component.repeatable = Some(Arc::new(entry.settings));
        entry.component.into()
    }
}

/// A fixed collection or server callback. The builder infers `Kind`.
#[derive(Clone, Debug)]
pub struct RepeatableState<Kind>(Prop<Items>, PhantomData<fn() -> Kind>);

impl<T: Into<Items>> From<T> for RepeatableState<()> {
    fn from(value: T) -> Self {
        Self(Prop::fixed(value.into()), PhantomData)
    }
}

impl<F, Fut, T> From<F> for RepeatableState<(Fut, T)>
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<Items> + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Prop::from(move |context| {
                let future = callback(context);
                async move { future.await.map(Into::into) }
            }),
            PhantomData,
        )
    }
}

type Rows = Vec<(String, Option<Instance>)>;

#[derive(Clone, Debug)]
enum Items {
    Json(Arc<Value>),
    Records(Arc<[Instance]>),
}

impl Items {
    fn rows(&self, limit: usize) -> laravel::Result<Rows> {
        match self {
            Self::Json(value) => json_rows(value, limit),
            Self::Records(records) => {
                check_limit(records.len(), limit)?;
                Ok(records
                    .iter()
                    .enumerate()
                    .map(|(index, record)| (index.to_string(), Some(Arc::clone(record))))
                    .collect())
            }
        }
    }
}

impl From<Value> for Items {
    fn from(value: Value) -> Self {
        Self::Json(Arc::new(value))
    }
}

impl<T: Send + Sync + 'static> From<Vec<T>> for Items {
    fn from(items: Vec<T>) -> Self {
        Self::Records(
            items
                .into_iter()
                .map(|item| Arc::new(item) as Instance)
                .collect(),
        )
    }
}

impl<T: Send + Sync + 'static, const N: usize> From<[T; N]> for Items {
    fn from(items: [T; N]) -> Self {
        Self::from(Vec::from(items))
    }
}

#[derive(Clone, Debug)]
pub(crate) struct Repeatable {
    presentation: Presentation,
    state: Option<Prop<Items>>,
    default: Prop<Items>,
    contained: Prop<bool>,
    grid: Responsive<usize>,
    table: Prop<Vec<TableColumn>>,
    item_limit: Limit,
}

impl Repeatable {
    pub(crate) fn check_schema(&self, schema: Option<&Schema>) -> laravel::Result<()> {
        if let (Some(columns), Some(schema)) = (self.table.value(), schema) {
            check_columns(columns.len(), schema)?;
        }
        Ok(())
    }

    async fn rows(&self, context: &Context) -> laravel::Result<Rows> {
        let path = &self.presentation.path;
        let limit = self.item_limit.resolve(context).await?;
        let mut rows = if let Some(state) = &self.state {
            state.resolve(context).await?.rows(limit)?
        } else if context.entry_scope.from_state {
            let keys = context.entry_items_at(path, limit);
            check_limit(keys.len(), limit)?;
            keys.into_iter().map(|key| (key, None)).collect()
        } else {
            subject_value(context, path, |value| json_rows(value, limit))?
        };
        if rows.is_empty() {
            rows = self.default.resolve(context).await?.rows(limit)?;
        }
        if rows.iter().any(|(_, item)| {
            item.as_ref()
                .and_then(|item| item.downcast_ref::<Value>())
                .is_some_and(|value| !value.is_object() && !value.is_array())
        }) {
            return Err(laravel::Error::msg(
                "repeatable entry JSON items must be objects or arrays",
            ));
        }
        Ok(rows)
    }

    pub(crate) async fn render(
        &self,
        component: &CustomComponent,
        entry: &Entry,
        context: &Context,
    ) -> laravel::Result<(Props, Vec<Node>, SchemaLayout)> {
        let rows = self.rows(context).await?;
        let columns = self.table.resolve(context).await?;
        if let Some(schema) = component.schema.value() {
            check_columns(columns.len(), schema)?;
        }
        let mut headers = Vec::with_capacity(columns.len());
        for column in &columns {
            headers.push(column.render(context).await?);
        }
        let props = self
            .presentation
            .props(Props::new(), context)
            .await?
            .prop("contained", &self.contained, context)
            .await?
            .insert("table", (!headers.is_empty()).then_some(headers));

        let owner = match &entry.key {
            Some(key) => format!("key:{key}"),
            None => format!("location:{}", entry.location),
        };
        let mut items = Vec::with_capacity(rows.len());
        for (index, (key, record)) in rows.into_iter().enumerate() {
            let mut inside = if let Some(record) = record {
                context
                    .for_instance(record.as_ref().type_id(), Some(record))
                    .with_entry_scope(&EntryScope::default())
            } else {
                let mut levels = context.container_levels().to_vec();
                if let Some(path) = self.presentation.path.strip_prefix('/') {
                    levels = vec![path.to_owned()];
                } else {
                    levels.push(self.presentation.path.clone());
                }
                levels.push(key.clone());
                context.at(&levels)
            }
            .with_item(&key, index);
            inside.entry_scope.inline_label = context.entry_scope.inline_label;
            inside.entry_scope.display_only = true;

            let schema = component.schema.resolve(&inside).await?;
            check_columns(columns.len(), &schema)?;
            // Object keys can contain dots, slashes and private identifiers. Keep the
            // selector server-side and scope even unkeyed siblings independently.
            let mut keys = entry.keys.clone();
            if let Some(key) = &component.key {
                keys.push(key.clone());
            }
            let mut segment = "repeatable-".to_owned();
            for byte in Sha256::digest(format!("{}:{owner}{key}", owner.len())) {
                write!(segment, "{byte:02x}").expect("writing to a string");
            }
            keys.push(segment);
            let children = Children::new(&[], &schema, &inside.entry_scope, false);
            let tree = tree::resolve(
                children,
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
            items.push(Node {
                kind: "repeatable-item".to_owned(),
                key: Some(keys.join(".")),
                hidden: false,
                hidden_when: None,
                props: Map::new(),
                expressions: Map::new(),
                schema: tree
                    .render_all(&tree.roots, &inside, inside.state())
                    .await?,
                schema_layout: schema
                    .layout
                    .with_overrides(component.columns.as_ref(), component.gap),
                column_span: Responsive::default(),
            });
        }
        Ok((
            props,
            items,
            SchemaLayout::default().with_overrides(Some(&self.grid), None),
        ))
    }
}

fn json_rows(value: &Value, limit: usize) -> laravel::Result<Rows> {
    let record = |item: &Value| Some(Arc::new(item.clone()) as Instance);
    match value {
        Value::Null => Ok(Vec::new()),
        Value::Object(items) => {
            check_limit(items.len(), limit)?;
            Ok(items
                .iter()
                .map(|(key, value)| (key.clone(), record(value)))
                .collect())
        }
        Value::Array(items) => {
            check_limit(items.len(), limit)?;
            Ok(items
                .iter()
                .enumerate()
                .map(|(index, value)| (index.to_string(), record(value)))
                .collect())
        }
        _ => Err(laravel::Error::msg(
            "repeatable entry state must be a list, keyed object or null",
        )),
    }
}

fn check_limit(count: usize, limit: usize) -> laravel::Result<()> {
    if count > limit {
        return Err(laravel::Error::msg(format!(
            "a repeatable entry holds {count} items, more than its item_limit() of {limit}"
        )));
    }
    Ok(())
}

fn check_columns(count: usize, schema: &Schema) -> laravel::Result<()> {
    if count != 0 && count != schema.components.len() {
        return Err(laravel::Error::msg(
            "a repeatable entry table needs one column per item component",
        ));
    }
    Ok(())
}
