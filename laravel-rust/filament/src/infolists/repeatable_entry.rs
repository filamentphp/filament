use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde_json::Value;

use super::{Presentation, subject_value};
use crate::forms::{DEFAULT_MAX_ITEMS_FOR_PROCESSING, Limit};
use crate::props::{Prop, Props};
use crate::schemas::{
    Component, CustomComponent, DisplayItem, DisplayItems, Responsive, TableColumn,
};
use crate::subject::Instance;
use crate::{Attribute, Attributes, Context};

/// Displays one read-only schema per item without registering fields. Use
/// [`Repeater`](crate::forms::Repeater) for an editable collection instead.
///
/// Callbacks for the entry's own settings, such as `label()`, `table()` and `grid()`,
/// read the collection from [`Context::entry_state`], as [`DisplayItems::columns`] describes it.
#[derive(Clone, Debug)]
pub struct RepeatableEntry {
    component: CustomComponent,
    presentation: Presentation,
    source: Source,
    contained: Prop<bool>,
    grid: Prop<Responsive<usize>>,
    table: Prop<Vec<TableColumn>>,
}

crate::component_builders!(RepeatableEntry);
super::presentation_builders!(RepeatableEntry, presentation);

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
            presentation: Presentation::new(path.into()),
            source: Source {
                state: None,
                default: Prop::fixed(Value::Null.into()),
                max_items_for_processing: DEFAULT_MAX_ITEMS_FOR_PROCESSING.into(),
            },
            contained: true.into(),
            grid: Prop::fixed(Responsive::default()),
            table: Prop::fixed(Vec::new()),
        }
    }

    /// Selects the attribute that `case` describes by its field name, with the attribute's
    /// label.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let attribute = Arc::new(case.attribute());
        let mut entry = Self::new(attribute.name());
        super::authorize_view(&mut entry.component, &attribute);
        entry.presentation.apply_attribute(attribute);
        entry
    }

    /// The attribute definition [`RepeatableEntry::from_attribute()`] built the entry from, or
    /// `None` for an entry built with a path.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.presentation.attribute_case.as_deref()
    }

    /// Overrides the schema's source. Pass JSON, a vector or array of native records,
    /// or a server callback returning one of these. Each record becomes the item subject.
    #[must_use]
    pub fn state<Kind>(mut self, state: impl Into<RepeatableState<Kind>>) -> Self {
        self.source.state = Some(state.into().0);
        self
    }

    /// Takes the same inputs as [`Self::state`], used only for missing, null or empty collections.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl Into<RepeatableState<Kind>>) -> Self {
        self.source.default = value.into().0;
        self
    }

    /// Sets the label. Blank text falls back to the last path segment.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.presentation.label(label.into());
        self
    }

    /// Visually hides the collection's label while keeping its accessible name.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.presentation.hidden_label = hidden.into();
        self
    }

    /// Overrides whether the inherited label position is beside the collection.
    #[must_use]
    pub fn inline_label(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.presentation.inline_label = Some(inline.into());
        self
    }

    /// Shows a hint when the collection has no items.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.presentation.placeholder = placeholder.into();
        self
    }

    /// Whether each item has a container, by default `true`.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.contained = contained.into();
        self
    }

    /// Arranges items across columns: a count, breakpoints, or a server callback that works
    /// them out each render from the collection. Use `columns()` for columns within each item.
    ///
    /// # Panics
    ///
    /// Panics for a fixed zero count or an empty array. A callback that returns one fails the render.
    #[must_use]
    pub fn grid(mut self, columns: impl Into<Prop<Responsive<usize>>>) -> Self {
        self.grid = columns.into();
        self
    }

    /// Displays a table with one column per immediate child. An empty list clears the table.
    #[must_use]
    pub fn table(mut self, columns: impl Into<Prop<Vec<TableColumn>>>) -> Self {
        self.table = columns.into();
        self
    }

    /// Rejects larger collections before rendering any item. Defaults to 100 per entry.
    #[must_use]
    pub fn max_items_for_processing(mut self, count: impl Into<Limit>) -> Self {
        self.source.max_items_for_processing = count.into();
        self
    }
}

impl From<RepeatableEntry> for Component {
    fn from(entry: RepeatableEntry) -> Self {
        let mut component = entry.component;
        let limit = entry.source.max_items_for_processing.fixed();
        component.supports_local_items = limit.is_some()
            && entry.source.state.is_none()
            && matches!(entry.source.default.value(), Some(Items::Json(value)) if value.is_null())
            && entry.presentation.supports_local_items()
            && entry.contained.is_local()
            && entry.grid.is_local()
            && entry.table.has_fixed_headers();
        super::infer_key(&mut component, &entry.presentation.path);

        let hint = entry.presentation.hint.actions_slot(
            entry
                .presentation
                .slot_key(component.key.as_deref(), "hintActions"),
        );
        component.slots.extend(hint);

        let source = Arc::new(entry.source);
        let presentation = Arc::new(entry.presentation);
        let path = presentation.path.clone();
        let table = Arc::new(entry.table);
        let validator = Arc::clone(&table);
        let mut items = DisplayItems::new("repeatable-item", move |context: Context| {
            let source = Arc::clone(&source);
            let path = path.clone();
            async move { source.rows(&context, &path).await }
        });
        items.columns = entry.grid;
        items.name = Some(presentation.path.clone());
        if component.supports_local_items {
            items.preview = limit.map(|limit| (presentation.path.clone(), limit));
        }

        component
            .display_items(items)
            .validate_item_schema_using(move |count, props| {
                validator.validate_item_schema(count, props)
            })
            .props(move |context: Context| {
                let presentation = Arc::clone(&presentation);
                let table = Arc::clone(&table);
                let contained = entry.contained.clone();
                async move {
                    let props = presentation
                        .props(Props::new(), &context)
                        .await?
                        .prop("contained", &contained, &context)
                        .await?;
                    Ok(props.insert("table", table.headers(&context).await?))
                }
            })
            .into()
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

#[derive(Clone, Debug)]
enum Items {
    Json(Arc<Value>),
    Records(Arc<[Instance]>),
}

impl Items {
    fn rows(&self, limit: usize) -> laravel::Result<Vec<DisplayItem>> {
        match self {
            Self::Json(value) => json_rows(value, limit),
            Self::Records(records) => {
                check_limit(records.len(), limit)?;
                records
                    .iter()
                    .enumerate()
                    .map(|(index, record)| row(index.to_string(), Arc::clone(record)))
                    .collect()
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
struct Source {
    state: Option<Prop<Items>>,
    default: Prop<Items>,
    max_items_for_processing: Limit,
}

impl Source {
    async fn rows(&self, context: &Context, path: &str) -> laravel::Result<Vec<DisplayItem>> {
        let limit = self.max_items_for_processing.resolve(context).await?;
        let mut rows = if let Some(state) = &self.state {
            state.resolve(context).await?.rows(limit)?
        } else if context.entry_scope.from_state {
            DisplayItem::from_state(context, path, limit)?
        } else {
            subject_value(context, path, |value| json_rows(value, limit))?
        };
        if rows.is_empty() {
            rows = self.default.resolve(context).await?.rows(limit)?;
        }
        Ok(rows)
    }
}

fn row(key: String, record: Instance) -> laravel::Result<DisplayItem> {
    if record
        .downcast_ref::<Value>()
        .is_some_and(|value| !value.is_object() && !value.is_array())
    {
        return Err(laravel::Error::msg(
            "repeatable entry JSON items must be objects or arrays",
        ));
    }
    Ok(DisplayItem::from_shared(key, record))
}

fn json_rows(value: &Value, limit: usize) -> laravel::Result<Vec<DisplayItem>> {
    match value {
        Value::Null => Ok(Vec::new()),
        Value::Object(items) => {
            check_limit(items.len(), limit)?;
            items
                .iter()
                .map(|(key, value)| row(key.clone(), Arc::new(value.clone())))
                .collect()
        }
        Value::Array(items) => {
            check_limit(items.len(), limit)?;
            items
                .iter()
                .enumerate()
                .map(|(index, value)| row(index.to_string(), Arc::new(value.clone())))
                .collect()
        }
        _ => Err(laravel::Error::msg(
            "repeatable entry state must be a list, keyed object or null",
        )),
    }
}

fn check_limit(count: usize, limit: usize) -> laravel::Result<()> {
    if count > limit {
        return Err(laravel::Error::msg(format!(
            "a repeatable entry holds {count} items, more than its max_items_for_processing() of {limit}"
        )));
    }
    Ok(())
}
