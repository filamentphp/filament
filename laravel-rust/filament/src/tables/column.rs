#[cfg(feature = "database")]
use std::any::TypeId;
use std::collections::BTreeSet;
#[cfg(feature = "database")]
use std::collections::HashSet;
use std::fmt;
use std::marker::PhantomData;
use std::sync::Arc;
#[cfg(feature = "database")]
use std::sync::{LazyLock, Mutex, PoisonError};

use laravel::str::Str;
#[cfg(feature = "database")]
use laravel::time::Timestamp;
#[cfg(feature = "database")]
use laravel::{db::Builder, model::Model};
use serde::Serialize;
use serde_json::{Map, Value};

use super::editable_column::EditableColumn;
use super::layout::{IntoLayoutSetting, Layout, Placement};
use super::search::ColumnSearch;
use super::text_column::TextSettings;
use crate::actions::Action;
use crate::expression::blank;
use crate::forms::{CallbackFuture, SelectOption};
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, browser_number, default_label, non_empty};
#[cfg(feature = "database")]
use crate::resources::Aggregate;
use crate::resources::{AttributeName, IntoAttributeNames, IntoRequirements, Record, Rule, Sort};
use crate::schemas::{Component, Node};
use crate::{Attribute, Attributes, Context};

type Compute = Box<dyn Fn(Context, Record<String>) -> CallbackFuture<Value> + Send + Sync>;
type Transform = Box<dyn Fn(Context, Value) -> CallbackFuture<Value> + Send + Sync>;

enum State {
    Fixed(Value),
    Using(Compute),
}

/// A fixed cell value or a calculation on a projected record. `Kind` is inferred.
pub struct ColumnState<Kind>(State, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for ColumnState<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ColumnState")
            .finish_non_exhaustive()
    }
}

impl<T: Into<Value>> From<T> for ColumnState<()> {
    fn from(value: T) -> Self {
        Self(State::Fixed(value.into()), PhantomData)
    }
}

impl<F, Fut> From<F> for ColumnState<(Fut,)>
where
    F: Fn(Context, Record<String>) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
{
    fn from(compute: F) -> Self {
        Self(
            State::Using(Box::new(move |context, record| {
                Box::pin(compute(context, record))
            })),
            PhantomData,
        )
    }
}

/// A condition or an ordered list of model fields. `Kind` is inferred.
pub trait IntoSortable<A, Kind> {
    #[doc(hidden)]
    fn into_sortable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>);
}

impl<A, T: Into<Rule<A, bool>>> IntoSortable<A, ()> for T {
    fn into_sortable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>) {
        (self.into(), None)
    }
}

impl<A, T: IntoAttributeNames<'static, Kind>, Kind> IntoSortable<A, (Kind,)> for T {
    fn into_sortable(self) -> (Rule<A, bool>, Option<Vec<AttributeName>>) {
        let fields = self.into_attribute_names();
        assert!(
            !fields.is_empty()
                && fields
                    .iter()
                    .all(|field| !field.name.trim().is_empty() && !field.name.contains('.')),
            "expected one or more sort fields on the model"
        );
        (true.into(), Some(fields))
    }
}

/// A data binding and a cell renderer. Use [`super::TextColumn`] for plain text.
pub struct Column<A = Context> {
    pub(crate) cell: Cell,
    pub(crate) sortable: Option<Arc<Rule<A, bool>>>,
    pub(crate) sort: Option<Arc<Sort<A>>>,
    pub(super) search: Option<ColumnSearch<A>>,
    pub(super) split_individual_search_terms: Option<Arc<Rule<A, bool>>>,
}

impl<A> Column<A> {
    crate::column_layout_builders!();

    #[doc(hidden)]
    pub fn placement(&mut self) -> &mut Placement {
        self.cell.placement.get_or_insert_default()
    }

    /// Binds a field to the registered React component `kind`.
    ///
    /// # Panics
    /// Panics for a blank type or label.
    #[must_use]
    pub fn custom(name: impl Into<AttributeName>, kind: impl Into<String>) -> Self {
        let name = name.into();
        let kind = kind.into();
        let label = default_label(name.name.before_last("."));
        assert!(
            !kind.trim().is_empty() && !label.trim().is_empty(),
            "a column needs a type and name"
        );
        Self {
            cell: Cell {
                name,
                kind,
                label: label.into(),
                placement: None,
                toggleable: false.into(),
                toggled_hidden_by_default: false.into(),
                state: None,
                default: None,
                placeholder: None,
                requirements: None,
                #[cfg(feature = "database")]
                aggregate: None,
                format: None,
                props: None,
                text: None,
                editable: None,
                click: None,
                attribute_case: None,
                pivot_visible: false,
            },
            sortable: None,
            sort: None,
            search: None,
            split_individual_search_terms: None,
        }
    }

    /// Binds the field of the attribute that `case` describes to the registered React component
    /// `kind`, as [`Column::custom`] binds a name or model column, with the attribute's label.
    /// It's sortable when the attribute's `sortable()` is fixed at `true`.
    ///
    /// # Panics
    /// Panics for a blank type or label.
    #[must_use]
    pub fn custom_from_attribute(case: impl Attributes, kind: impl Into<String>) -> Self {
        Self::with_attribute(case.attribute(), kind)
    }

    pub(super) fn with_attribute(attribute: Attribute, kind: impl Into<String>) -> Self {
        Self::custom(attribute.column_name(), kind).bind_attribute(attribute)
    }

    /// Takes the attribute's label and fixed `sortable()` setting, and keeps the attribute.
    fn bind_attribute(mut self, attribute: Attribute) -> Self {
        if let Some(label) = &attribute.label {
            self = self.label(label.clone());
        }
        // An attribute's sort callback takes the form's context, which sorting a list doesn't have.
        if attribute.sortable.value() == Some(&true) {
            self = self.sortable(true);
        }
        self.cell.attribute_case = Some(Arc::new(attribute));
        self
    }

    /// Binds the value of the attribute that `case` describes on the link to a relationship table's
    /// owner, such as a member's role on a team, to the registered React component `kind`. The
    /// column's name is `pivot.` and the attribute's name. It's shown only when the attribute's
    /// view decision allows it on the owner, and only in a many-to-many relationship table.
    ///
    /// # Panics
    /// Panics for a blank type or label.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn custom_from_pivot_attribute(case: impl Attributes, kind: impl Into<String>) -> Self {
        let mut attribute = case.attribute();
        attribute.pivot = true;
        // The default label comes from the attribute's name, not the `pivot` prefix.
        let label = default_label(attribute.name());
        Self::custom(pivot_name(attribute.name()), kind)
            .label(label)
            .bind_attribute(attribute)
    }

    /// The attribute definition [`Column::custom_from_attribute`] built the column from, or
    /// `None` for a column built with a name.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.cell.attribute_case.as_deref()
    }

    /// Overrides the heading inferred from the name.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.cell.label = label.into();
        self
    }

    /// Allows users to show or hide the column. Resets its default to visible.
    #[must_use]
    pub fn toggleable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.cell.toggleable = condition.into();
        self.toggled_hidden_by_default(false)
    }

    /// Hides a toggleable column until the user chooses to show it.
    #[must_use]
    pub fn toggled_hidden_by_default(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.cell.toggled_hidden_by_default = condition.into();
        self
    }

    /// Allows sorting by the bound attribute or an ordered list of fields. Replaces any query.
    #[must_use]
    pub fn sortable<Kind>(mut self, condition: impl IntoSortable<A, Kind>) -> Self {
        let (condition, fields) = condition.into_sortable();
        self.sortable = Some(Arc::new(condition));
        self.sort = fields.map(|fields| Arc::new(Sort::Fields(fields)));
        self
    }

    /// Orders the filtered model query when the column is selected, keeping its condition.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn sortable_query<M: Model>(
        mut self,
        order: impl Fn(&A, Builder<M>, super::Direction) -> Builder<M> + Send + Sync + 'static,
    ) -> Self {
        self.sort = Some(Arc::new(Sort::by_query(order)));
        self
    }

    /// Replaces the binding with a scalar, null or a calculation on a projected record.
    #[must_use]
    pub fn state<Kind>(mut self, state: impl Into<ColumnState<Kind>>) -> Self {
        #[cfg(feature = "database")]
        {
            self.cell.aggregate = None;
        }
        self.cell.state = Some(state.into().0);
        self
    }

    /// Displays this scalar, null or calculation on a projected record when the record's value
    /// is null, blank text or an empty list.
    #[must_use]
    pub fn default<Kind>(mut self, state: impl Into<ColumnState<Kind>>) -> Self {
        self.cell.default = Some(state.into().0);
        self
    }

    /// Shows this text while the cell has no value. Empty text shows none. A callback reads
    /// the record with [`Context::column_record`].
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.cell.placeholder = Some(placeholder.into());
        self
    }

    /// Selects additional readable fields for this column's calculation only.
    #[must_use]
    pub fn requires<Kind>(mut self, names: impl IntoRequirements<Kind>) -> Self {
        self.cell.requirements = Some(names.requirements());
        self
    }

    /// Removes the calculation's extra inputs.
    #[must_use]
    pub fn without_requires(mut self) -> Self {
        self.cell.requirements = None;
        self
    }

    /// Changes the displayed state without changing the binding.
    #[must_use]
    pub fn format_state_using<Fut>(
        mut self,
        format: impl Fn(Context, Value) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.cell.format = Some(Box::new(move |context, state| {
            Box::pin(format(context, state))
        }));
        self
    }

    /// Adds props to the registered renderer using the formatted state.
    #[must_use]
    pub fn props<Fut, P: Serialize>(
        mut self,
        props: impl Fn(Context, Value) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<P>> + Send + 'static,
    {
        self.cell.props = Some(Box::new(move |context, state| {
            let future = props(context, state);
            Box::pin(async move { Ok(serde_json::to_value(future.await?)?) })
        }));
        self
    }

    fn click(&mut self) -> &mut CellClick {
        self.cell.click.get_or_insert_default()
    }

    /// Opens the URL when the cell is clicked, instead of the row's URL or action. A callback
    /// that returns `None` or an empty string leaves that record's cell without a link. Validate
    /// untrusted destinations first.
    ///
    /// # Panics
    /// Panics for an editable column, whose control keeps its own click.
    #[must_use]
    pub fn url<Kind>(
        mut self,
        url: impl IntoLayoutSetting<Option<String>, Record<String>, Kind>,
    ) -> Self {
        assert!(
            !self.cell.is_editable(),
            "an editable column cannot open a URL; its control keeps its own click"
        );
        self.click().url = Some(url.into_layout_setting());
        self
    }

    /// Sets whether the cell's URL opens in a new tab.
    ///
    /// # Panics
    /// Panics for an editable column, whose control keeps its own click.
    #[must_use]
    pub fn open_url_in_new_tab<Kind>(
        mut self,
        condition: impl IntoLayoutSetting<bool, Record<String>, Kind>,
    ) -> Self {
        assert!(
            !self.cell.is_editable(),
            "an editable column cannot open a URL; its control keeps its own click"
        );
        self.click().open_url_in_new_tab = condition.into_layout_setting();
        self
    }

    /// Runs `action` for the cell's record when the cell is clicked, instead of the row's URL or
    /// action. A [`url()`](Self::url) takes precedence. The action's name must differ from the
    /// table's record actions and other cell actions.
    ///
    /// # Panics
    /// Panics for an editable column, whose control keeps its own click.
    #[must_use]
    pub fn action(mut self, action: Action) -> Self {
        assert!(
            !self.cell.is_editable(),
            "an editable column cannot run an action; its control keeps its own click"
        );
        self.click().action = Some(action.into());
        self
    }

    /// Stops the cell from opening its URL, running its action or triggering the row's.
    ///
    /// # Panics
    /// Panics for an editable column, whose control keeps its own click. Use `disabled()` to
    /// disable its control.
    #[must_use]
    pub fn disabled_click<Kind>(
        mut self,
        condition: impl IntoLayoutSetting<bool, Record<String>, Kind>,
    ) -> Self {
        assert!(
            !self.cell.is_editable(),
            "an editable column cannot disable its click; use `disabled()` to disable its control"
        );
        self.click().disabled = condition.into_layout_setting();
        self
    }
}

impl<A> fmt::Debug for Column<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Column")
            .field("name", &self.cell.name)
            .field("kind", &self.cell.kind)
            .finish_non_exhaustive()
    }
}

pub(crate) struct Cell {
    pub name: AttributeName,
    pub(crate) attribute_case: Option<Arc<Attribute>>,
    /// Whether a relationship table's owner allows viewing this pivot column.
    pub(crate) pivot_visible: bool,
    pub(super) text: Option<Box<TextSettings>>,
    pub(super) editable: Option<Box<EditableColumn>>,
    pub(super) click: Option<Box<CellClick>>,
    pub(super) placement: Option<Box<Placement>>,
    pub(super) toggleable: Prop<bool>,
    pub(super) toggled_hidden_by_default: Prop<bool>,
    pub requirements: Option<Prop<Vec<AttributeName>>>,
    #[cfg(feature = "database")]
    pub aggregate: Option<Aggregate>,
    pub(super) kind: String,
    pub(super) label: Prop<String>,
    state: Option<State>,
    default: Option<State>,
    placeholder: Option<Prop<String>>,
    pub format: Option<Transform>,
    props: Option<Transform>,
}

impl Cell {
    pub(crate) fn is_editable(&self) -> bool {
        self.editable.is_some()
    }

    pub(crate) fn is_pivot(&self) -> bool {
        self.attribute_case
            .as_ref()
            .is_some_and(|attribute| attribute.pivot)
    }

    pub(crate) async fn can_view_column(&self) -> laravel::Result<bool> {
        if self.is_pivot() {
            return Ok(self.pivot_visible);
        }
        match &self.attribute_case {
            Some(attribute) => Ok(attribute
                .view_authorization_response(None::<&()>)
                .await?
                .allowed()),
            None => Ok(true),
        }
    }

    pub(super) async fn can_read(
        &self,
        context: &Context,
        record: &Record<String>,
    ) -> laravel::Result<bool> {
        if self.bound() && !record.attributes.contains_key(self.name.name) {
            return Ok(false);
        }
        if self.is_pivot() {
            return Ok(self.pivot_visible);
        }
        match &self.attribute_case {
            Some(attribute) => Ok(attribute.view_access(context).await?.allowed()),
            None => Ok(true),
        }
    }

    pub fn bound(&self) -> bool {
        #[cfg(feature = "database")]
        if self.related() {
            return false;
        }
        self.state.is_none()
    }

    #[cfg(feature = "database")]
    pub fn related(&self) -> bool {
        self.aggregate.is_some() || self.state.is_none() && self.name.name.contains('.')
    }

    /// Whether a callback may read the record, which then holds every bound attribute. Rust
    /// can't tell whether a text setting's closure reads it, so any closure counts.
    #[cfg(feature = "database")]
    pub fn needs_bound_attributes(&self) -> bool {
        matches!(self.state, Some(State::Using(_)))
            || matches!(self.default, Some(State::Using(_)))
            || self.reads_record()
    }

    /// Whether the text settings or the placeholder have callbacks that may read the record.
    fn reads_record(&self) -> bool {
        self.text.as_ref().is_some_and(|text| text.uses_callbacks())
            || self
                .placeholder
                .as_ref()
                .is_some_and(|placeholder| !placeholder.is_local())
    }

    #[cfg(feature = "database")]
    pub(super) fn set_aggregate(&mut self, aggregate: Aggregate) {
        self.state = None;
        self.aggregate = Some(aggregate);
    }

    pub async fn label(&self, context: &Context) -> laravel::Result<String> {
        self.label.resolve(context).await
    }

    pub(super) fn enum_options(&self) -> &[SelectOption] {
        self.attribute_case
            .as_deref()
            .filter(|_| self.kind == "text-column")
            .and_then(Attribute::enum_options)
            .unwrap_or_default()
    }

    pub async fn render(
        &self,
        context: &Context,
        record: &Record<String>,
        inputs: Option<&[AttributeName]>,
        visible: Option<&BTreeSet<&str>>,
        options: &[SelectOption],
    ) -> laravel::Result<Node> {
        // Extra inputs belong only to the cell that requested them.
        let projected = || {
            let mut record = record.clone();
            if let Some(visible) = visible {
                record.attributes.retain(|name, _| {
                    visible.contains(name.as_str())
                        || inputs
                            .is_some_and(|inputs| inputs.iter().any(|input| input.name == name))
                });
            }
            record
        };
        let mut state = match &self.state {
            Some(State::Fixed(value)) => value.clone(),
            Some(State::Using(compute)) => compute(context.clone(), projected()).await?,
            None => record
                .attributes
                .get(self.name.name)
                .cloned()
                .unwrap_or_default(),
        };
        if blank(&state)
            && let Some(default) = &self.default
        {
            state = match default {
                State::Fixed(value) => value.clone(),
                State::Using(compute) => compute(context.clone(), projected()).await?,
            };
        }
        let with_record;
        let context = if self.reads_record() {
            let mut here = context.clone();
            here.column_record = Some(Arc::new(projected()));
            with_record = here;
            &with_record
        } else {
            context
        };
        let mut props = if let Some(text) = &self.text {
            if text.formatting.format.is_none() {
                self.normalize_timestamp(&mut state);
            }
            text.render(context, state, options).await?
        } else if self.kind == "text-column"
            && let Value::Array(values) = state
        {
            let mut items = Vec::with_capacity(values.len());
            for value in values.into_iter().filter(|value| !blank(value)) {
                items.push(Value::Object(self.item(context, value, options).await?));
            }
            Map::from_iter([
                ("state".to_owned(), Value::Null),
                ("items".to_owned(), Value::Array(items)),
            ])
        } else {
            self.item(context, state, options).await?
        };
        // A text cell whose format empties a filled value shows no placeholder.
        let missing = if self.text.is_some() {
            props.get("state").is_none_or(Value::is_null)
        } else {
            props.get("state").is_none_or(blank)
        };
        if missing
            && !props.contains_key("items")
            && let Some(placeholder) = &self.placeholder
            && let Some(placeholder) = non_empty(
                placeholder
                    .resolve(&column_context(context, &Value::Null))
                    .await?,
            )
        {
            props.insert("placeholder".to_owned(), Value::String(placeholder));
        }
        Ok(Node {
            kind: self.kind.clone(),
            props,
            ..Node::default()
        })
    }

    /// Formats a bound timestamp as Laravel PHP sends a date cast.
    fn normalize_timestamp(&self, state: &mut Value) {
        #[cfg(feature = "database")]
        if self.kind == "text-column"
            && self.bound()
            && self.name.value_type.is_some_and(|kind| {
                kind == TypeId::of::<Timestamp>() || kind == TypeId::of::<Option<Timestamp>>()
            })
            && let Some(value) = state.as_str()
            && let Ok(timestamp) = value.parse::<Timestamp>()
        {
            *state = Value::String(timestamp.strftime("%Y-%m-%d %H:%M:%S").to_string());
        }
        #[cfg(not(feature = "database"))]
        let _ = state;
    }

    async fn item(
        &self,
        context: &Context,
        mut state: Value,
        options: &[SelectOption],
    ) -> laravel::Result<Map<String, Value>> {
        let option = option_for(options, &state);
        let (color, icon) = match option {
            Some(option) => {
                let style = TextStyle::default();
                let (color, icon) = (style.color(Some(option)), style.icon(Some(option)));
                (color.resolve(context).await?, icon.resolve(context).await?)
            }
            None => (None, None),
        };
        if self.format.is_none()
            && let Some(option) = option
        {
            state = Value::String(option.label().into_owned());
        }
        if self.format.is_none() {
            self.normalize_timestamp(&mut state);
        }
        if let Some(format) = &self.format {
            state = format(column_context(context, &state), state).await?;
        }
        if state.is_array() || state.is_object() {
            return Err(laravel::Error::msg(
                "a table cell needs a scalar value or null",
            ));
        }
        let mut props = if let Some(props) = &self.props {
            let Value::Object(values) = props(context.clone(), state.clone()).await? else {
                return Err(laravel::Error::msg("column props must be an object"));
            };
            values
        } else {
            Map::new()
        };
        props.insert("state".to_owned(), browser_number(state));
        if let Some(color) = color {
            props.insert("color".to_owned(), serde_json::to_value(color)?);
        }
        if let Some(icon) = icon {
            props.insert("icon".to_owned(), Value::String(icon));
        }
        Ok(props)
    }
}

/// What clicking a cell does instead of the row's URL or action.
pub(super) struct CellClick {
    pub url: Option<Prop<Option<String>>>,
    open_url_in_new_tab: Prop<bool>,
    pub action: Option<Component>,
    disabled: Prop<bool>,
}

impl CellClick {
    /// The target for the record in the context's layout row. A disabled click wins, then a
    /// URL the record has, then the action.
    pub async fn target(&self, context: &Context) -> laravel::Result<Option<CellTarget>> {
        if self.disabled.resolve(context).await? {
            return Ok(Some(CellTarget::Disabled));
        }
        if let Some(url) = &self.url
            && let Some(url) = url.resolve(context).await?.filter(|url| !url.is_empty())
        {
            let new_tab = self.open_url_in_new_tab.resolve(context).await?;
            return Ok(Some(CellTarget::Url { url, new_tab }));
        }
        Ok(self.action.is_some().then_some(CellTarget::Action))
    }
}

impl Default for CellClick {
    fn default() -> Self {
        Self {
            url: None,
            open_url_in_new_tab: false.into(),
            action: None,
            disabled: false.into(),
        }
    }
}

pub(super) enum CellTarget {
    Url { url: String, new_tab: bool },
    Action,
    Disabled,
}

pub(super) fn column_context(context: &Context, state: &Value) -> Context {
    let mut context = context.clone();
    context.column_state = Some(Arc::new(state.clone()));
    context
}

/// Adds the shared column setters and conversion to a custom `Column` wrapper.
#[macro_export]
macro_rules! column_builders {
    ($type:ident) => {
        $crate::column_builders!(@methods $type);
        $crate::column_builders!(@click $type);

        impl<A> From<$type<A>> for $crate::tables::Column<A> {
            fn from(column: $type<A>) -> Self {
                column.column
            }
        }
    };
    (@click $type:ident) => {
        // Editable columns omit `@click`: their control keeps its own click.
        impl<A> $type<A> {
            /// Opens the URL when the cell is clicked, instead of the row's URL or action. A
            /// callback that returns `None` or an empty string leaves that record's cell without
            /// a link. Validate untrusted destinations first.
            #[must_use]
            pub fn url<Kind>(
                mut self,
                url: impl $crate::tables::IntoLayoutSetting<
                    Option<String>,
                    $crate::resources::Record<String>,
                    Kind,
                >,
            ) -> Self {
                self.column = self.column.url(url);
                self
            }

            /// Sets whether the cell's URL opens in a new tab.
            #[must_use]
            pub fn open_url_in_new_tab<Kind>(
                mut self,
                condition: impl $crate::tables::IntoLayoutSetting<
                    bool,
                    $crate::resources::Record<String>,
                    Kind,
                >,
            ) -> Self {
                self.column = self.column.open_url_in_new_tab(condition);
                self
            }

            /// Runs `action` for the cell's record when the cell is clicked, instead of the
            /// row's URL or action. A `url()` takes precedence. The action's name must differ
            /// from the table's record actions and other cell actions.
            #[must_use]
            pub fn action(mut self, action: $crate::actions::Action) -> Self {
                self.column = self.column.action(action);
                self
            }

            /// Stops the cell from opening its URL, running its action or triggering the row's.
            #[must_use]
            pub fn disabled_click<Kind>(
                mut self,
                condition: impl $crate::tables::IntoLayoutSetting<
                    bool,
                    $crate::resources::Record<String>,
                    Kind,
                >,
            ) -> Self {
                self.column = self.column.disabled_click(condition);
                self
            }
        }
    };
    (@methods $type:ident) => {
        $crate::column_builders!(@base $type);
        impl<A> $type<A> {
            /// Formats a value for display without changing its binding.
            #[must_use]
            pub fn format_state_using<Fut>(
                mut self,
                format: impl Fn($crate::Context, $crate::__private::serde_json::Value) -> Fut
                + Send
                + Sync
                + 'static,
            ) -> Self
            where
                Fut: Future<
                        Output = $crate::__private::laravel::Result<
                            $crate::__private::serde_json::Value,
                        >,
                    > + Send
                    + 'static,
            {
                self.column = self.column.format_state_using(format);
                self
            }
        }
    };
    (@base $type:ident) => {
        $crate::column_database_builders!($type);
        impl<A> $type<A> {
            $crate::column_layout_builders!(column);

            /// Selects extra readable fields for this calculation only.
            #[must_use]
            pub fn requires<Kind>(
                mut self,
                names: impl $crate::resources::IntoRequirements<Kind>,
            ) -> Self {
                self.column = self.column.requires(names);
                self
            }

            /// Removes the calculation's extra inputs.
            #[must_use]
            pub fn without_requires(mut self) -> Self {
                self.column = self.column.without_requires();
                self
            }

            /// The attribute definition `from_attribute()` built the column from, or `None`
            /// for a column built with a name.
            #[must_use]
            pub fn attribute_case(&self) -> Option<&$crate::Attribute> {
                self.column.attribute_case()
            }

            /// Overrides the column heading.
            #[must_use]
            pub fn label(mut self, label: impl Into<$crate::props::Prop<String>>) -> Self {
                self.column = self.column.label(label);
                self
            }

            /// Allows users to show or hide the column. Resets its default to visible.
            #[must_use]
            pub fn toggleable(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                self.column = self.column.toggleable(condition);
                self
            }

            /// Hides a toggleable column until the user chooses to show it.
            #[must_use]
            pub fn toggled_hidden_by_default(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                self.column = self.column.toggled_hidden_by_default(condition);
                self
            }

            /// Allows sorting by the bound attribute or an ordered list of fields.
            #[must_use]
            pub fn sortable<Kind>(
                mut self,
                condition: impl $crate::tables::IntoSortable<A, Kind>,
            ) -> Self {
                self.column = self.column.sortable(condition);
                self
            }

            /// Enables search or chooses alternative fields to match.
            #[must_use]
            pub fn searchable<Kind>(
                mut self,
                condition: impl $crate::tables::IntoSearchable<A, Kind>,
            ) -> Self {
                self.column = self.column.searchable(condition);
                self
            }

            /// Adds an individual search input for this column.
            #[must_use]
            pub fn searchable_is_individual(mut self, condition: bool) -> Self {
                self.column = self.column.searchable_is_individual(condition);
                self
            }

            /// Includes this column in global searches.
            #[must_use]
            pub fn searchable_is_global(mut self, condition: bool) -> Self {
                self.column = self.column.searchable_is_global(condition);
                self
            }

            /// Overrides word splitting for this column's individual search only.
            #[must_use]
            pub fn split_individual_search_terms(
                mut self,
                condition: impl Into<$crate::resources::Rule<A, bool>>,
            ) -> Self {
                self.column = self.column.split_individual_search_terms(condition);
                self
            }

            /// Restores the table's word splitting setting.
            #[must_use]
            pub fn without_split_individual_search_terms(mut self) -> Self {
                self.column = self.column.without_split_individual_search_terms();
                self
            }

            /// Replaces the attribute binding with fixed or computed state.
            #[must_use]
            pub fn state<Kind>(
                mut self,
                state: impl Into<$crate::tables::ColumnState<Kind>>,
            ) -> Self {
                self.column = self.column.state(state);
                self
            }

            /// Displays this scalar, null or calculation on a projected record when the
            /// record's value is null, blank text or an empty list.
            #[must_use]
            pub fn default<Kind>(
                mut self,
                state: impl Into<$crate::tables::ColumnState<Kind>>,
            ) -> Self {
                self.column = self.column.default(state);
                self
            }

            /// Shows this text while the cell has no value. Empty text shows none.
            #[must_use]
            pub fn placeholder(
                mut self,
                placeholder: impl Into<$crate::props::Prop<String>>,
            ) -> Self {
                self.column = self.column.placeholder(placeholder);
                self
            }
        }
    };
}

/// An array or vector of columns or groups, or a tuple of up to twelve different types.
pub trait IntoColumns<A, Kind> {
    #[doc(hidden)]
    fn into_columns(self) -> Vec<Layout<Column<A>>>;
}

impl<A, I: IntoIterator<Item: Into<Layout<Column<A>>>>> IntoColumns<A, ()> for I {
    fn into_columns(self) -> Vec<Layout<Column<A>>> {
        self.into_iter().map(Into::into).collect()
    }
}

macro_rules! columns {
    ($($item:ident $index:tt),+) => {
        impl<Access, $($item: Into<Layout<Column<Access>>>),+> IntoColumns<Access, Self> for ($($item,)+) {
            fn into_columns(self) -> Vec<Layout<Column<Access>>> {
                vec![$(self.$index.into()),+]
            }
        }
    };
}

columns!(A 0);
columns!(A 0, B 1);
columns!(A 0, B 1, C 2);
columns!(A 0, B 1, C 2, D 3);
columns!(A 0, B 1, C 2, D 3, E 4);
columns!(A 0, B 1, C 2, D 3, E 4, F 5);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10);
columns!(A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11);

/// The `'static` name of the pivot column for `attribute`, kept once per attribute name.
#[cfg(feature = "database")]
fn pivot_name(attribute: &str) -> &'static str {
    static NAMES: LazyLock<Mutex<HashSet<&'static str>>> = LazyLock::new(Mutex::default);
    let name = format!("pivot.{attribute}");
    let mut names = NAMES.lock().unwrap_or_else(PoisonError::into_inner);
    if let Some(name) = names.get(name.as_str()) {
        return name;
    }
    let name: &'static str = Box::leak(name.into_boxed_str());
    names.insert(name);
    name
}
