use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use laravel::auth::Access;
use laravel::db::Builder;
use laravel::model::{Model, Relation};
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::actions::Customize;
use super::relationship::choices_query;
use super::{
    Association, MAX_LABELS, Select, SelectActionCustomizer, SelectDefault, SelectOption,
    SelectOptionLabel, SelectOptions, enabled_labels, first_unique_values,
};
use crate::actions::Action;
use crate::forms::{BoxFuture, CallbackFuture, Field, FieldBase, FieldName, ResolvedField};
use crate::props::{Prop, Props, non_empty};
use crate::resources::{AttributeName, selection_limit};
use crate::schemas::{Method, MethodMode, Modal};
use crate::tables::{Picker, PickerSource, Table};
use crate::{Color, Context, Width};

type Read = Arc<dyn Fn(Context, Map<String, Value>, Picker) -> CallbackFuture<Value> + Send + Sync>;
type Source = Arc<dyn Fn(Association, Context) -> CallbackFuture<PickerSource> + Send + Sync>;

/// A standalone or resource table, or a callback returning one for the form's current state.
#[derive(Debug)]
pub struct TableConfiguration<A>(Prop<Arc<Table<A>>>);

impl<A: Send + Sync + 'static> From<Table<A>> for TableConfiguration<A> {
    fn from(table: Table<A>) -> Self {
        Self(Prop::fixed(Arc::new(table.for_picker())))
    }
}

impl<A, F, Fut> From<F> for TableConfiguration<A>
where
    A: Send + Sync + 'static,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Table<A>>> + Send + 'static,
{
    fn from(configure: F) -> Self {
        Self(Prop::from(move |context| {
            let table = configure(context);
            async move { Ok(Arc::new(table.await?.for_picker())) }
        }))
    }
}

/// A select that browses existing records in a read-only table in a modal.
#[derive(Clone)]
pub struct ModalTableSelect {
    select: Select,
    table: Option<Read>,
    source: Option<Source>,
    custom_labels: bool,
    arguments: Prop<Value>,
    action: Option<Customize<()>>,
    badge: Option<Prop<bool>>,
    badge_color: Option<Prop<Color>>,
}

field_builders!(ModalTableSelect, own_default, attribute_only);

impl ModalTableSelect {
    /// Creates a picker for the given field or model column.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        let mut select = Select::new(name);
        "modalTableSelect".clone_into(&mut select.field.kind);
        Self {
            select,
            table: None,
            source: None,
            custom_labels: false,
            arguments: json!({}).into(),
            action: None,
            badge: None,
            badge_color: None,
        }
    }

    /// Replaces the table used for browsing, without changing the field's choices.
    #[must_use]
    pub fn table_configuration<A: Send + Sync + 'static>(
        mut self,
        table: impl Into<TableConfiguration<A>>,
    ) -> Self {
        let table = table.into().0;
        self.table = Some(Arc::new(move |context, arguments, picker| {
            let table = table.clone();
            Box::pin(async move {
                table
                    .resolve(&context)
                    .await?
                    .read_picker(context, arguments, picker)
                    .await
            })
        }));
        self
    }

    /// Makes a JSON object available through `context.arguments()` in the table.
    #[must_use]
    pub fn table_arguments(mut self, arguments: impl Into<Prop<Value>>) -> Self {
        self.arguments = arguments.into();
        self
    }

    /// Customizes the trigger and its modal. The field owns the operation.
    #[must_use]
    pub fn select_action<Kind>(
        mut self,
        customize: impl Into<SelectActionCustomizer<Kind, ()>>,
    ) -> Self {
        self.action = Some(customize.into().0);
        self
    }

    /// Restores the default selection action.
    #[must_use]
    pub fn without_select_action(mut self) -> Self {
        self.action = None;
        self
    }

    /// Displays the selected labels as badges instead of text.
    #[must_use]
    pub fn badge(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.badge = Some(condition.into());
        self
    }

    /// Restores the default: badges for multiple choices, text for a single choice.
    #[must_use]
    pub fn without_badge(mut self) -> Self {
        self.badge = None;
        self
    }

    /// Sets the color of the selected labels when displayed as badges.
    #[must_use]
    pub fn badge_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.badge_color = Some(color.into());
        self
    }

    /// Restores the primary badge color.
    #[must_use]
    pub fn without_badge_color(mut self) -> Self {
        self.badge_color = None;
        self
    }

    /// Uses a belongs-to or many-to-many relationship for the choices and their labels.
    #[must_use]
    pub fn relationship<M: Model, N: Model + Serialize, R: Relation<M, Related = N>>(
        mut self,
        relation: R,
        title: impl Into<Prop<AttributeName<String>>>,
    ) -> Self {
        self.select = self.select.relationship(relation, title);
        self.with_source(relation)
    }

    /// Uses a relationship with labels from `get_option_label_from_record_using()`.
    #[must_use]
    pub fn relationship_without_title<
        M: Model,
        N: Model + Serialize,
        R: Relation<M, Related = N>,
    >(
        mut self,
        relation: R,
    ) -> Self {
        self.select = self.select.relationship_without_title(relation);
        self.with_source(relation)
    }

    fn with_source<M: Model, N: Model + Serialize>(
        mut self,
        relation: impl Relation<M, Related = N>,
    ) -> Self {
        let native = relation.__relation();
        self.custom_labels = false;
        self.source = Some(Arc::new(move |association, context| {
            Box::pin(async move {
                let (query, _) = choices_query(&association, &context, native, None).await?;
                Ok(PickerSource::new(query))
            })
        }));
        self
    }

    /// Restricts the relationship query for browsing, resolving choices and saving.
    #[must_use]
    pub fn relationship_modify_query_using<N: Model, F, Fut>(mut self, modify: F) -> Self
    where
        F: Fn(Context, Builder<N>, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        self.select = self.select.relationship_modify_query_using(modify);
        self
    }

    /// Excludes the current record from a self-referencing relationship.
    #[must_use]
    pub fn relationship_ignore_record(mut self, ignore: bool) -> Self {
        self.select = self.select.relationship_ignore_record(ignore);
        self
    }

    /// Checks each related record before showing, selecting or saving it.
    #[must_use]
    pub fn authorize_option_using<N: Model, F, Fut, A>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<A>> + Send + 'static,
        A: Into<Access>,
    {
        self.select = self.select.authorize_option_using(authorize);
        self
    }

    /// Removes the `authorize_option_using()` restriction.
    #[must_use]
    pub fn without_authorize_option_using(mut self) -> Self {
        self.select = self.select.without_authorize_option_using();
        self
    }

    /// Builds each label from the related record.
    #[must_use]
    pub fn get_option_label_from_record_using<N: Model, F, Fut, L>(mut self, label: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.select = self.select.get_option_label_from_record_using(label);
        self
    }

    /// Restores labels from the relationship title column.
    #[must_use]
    pub fn without_get_option_label_from_record_using(mut self) -> Self {
        self.select = self.select.without_get_option_label_from_record_using();
        self
    }

    /// Sets additional values for a many-to-many link.
    #[must_use]
    pub fn pivot_data(mut self, data: impl Into<Prop<Value>>) -> Self {
        self.select = self.select.pivot_data(data);
        self
    }

    /// Sets the choices using the same option sources as [`Select::options`].
    #[must_use]
    pub fn options(mut self, options: impl Into<SelectOptions>) -> Self {
        self.select = self.select.options(options);
        self
    }

    /// Resolves and validates chosen values for a remote source.
    #[must_use]
    pub fn get_option_labels_using<F, Fut>(mut self, labels: F) -> Self
    where
        F: Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<SelectOption>>> + Send + 'static,
    {
        self.select = self.select.get_option_labels_using(labels);
        self.custom_labels = true;
        self
    }

    /// Restores the option source's own labels and validation.
    #[must_use]
    pub fn without_option_labels_using(mut self) -> Self {
        self.select = self.select.without_option_labels_using();
        self.custom_labels = false;
        self
    }

    /// Prevents selection of options matching the predicate.
    #[must_use]
    pub fn disable_option_when<F, Fut>(mut self, disable: F) -> Self
    where
        F: Fn(Context, String, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.select = self.select.disable_option_when(disable);
        self
    }

    /// Prevents selecting an option already used in another repeater item.
    #[must_use]
    pub fn disable_options_when_selected_in_sibling_repeater_items(mut self) -> Self {
        self.select = self
            .select
            .disable_options_when_selected_in_sibling_repeater_items();
        self
    }

    /// Allows multiple selections. By default, follows the relationship's cardinality.
    #[must_use]
    pub fn multiple(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.select = self.select.multiple(condition);
        self
    }

    /// Requires at least this many choices on submission.
    #[must_use]
    pub fn min_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.select = self.select.min_items(count);
        self
    }

    /// Limits the selection across all pages.
    #[must_use]
    pub fn max_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.select = self.select.max_items(count);
        self
    }

    /// Sets the starting selection.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl Into<SelectDefault<Kind>>) -> Self {
        self.select = self.select.default(value);
        self
    }

    /// Shows text while the selection is empty.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.select = self.select.placeholder(placeholder);
        self
    }

    async fn action(&self, context: &Context) -> laravel::Result<Action> {
        let action = Action::new("select")
            .label(Prop::translated("filament-forms::components.modal_table_select.actions.select.label"))
            .icon("forms::components.modal-table-select.actions.select")
            .modal(Modal::new().slide_over(true).width(Width::FourExtraLarge)
                .heading(self.select.field.label.clone())
                .cancel_action_label(Prop::translated("filament-actions::modal.actions.cancel.label"))
                .submit_action_label(Prop::translated("filament-forms::components.modal_table_select.actions.select.actions.select.label")));
        match &self.action {
            Some(customize) => {
                customize(context.with_state(context.state().snapshot()), action, ()).await
            }
            None => Ok(action),
        }
    }

    fn has_remote_choices(&self) -> bool {
        self.select.search.is_some() || self.select.field.association.is_some()
    }

    async fn labels(
        &self,
        context: &Context,
        keys: &[&str],
    ) -> laravel::Result<Map<String, Value>> {
        let mut labels = Map::new();
        let size = if self.has_remote_choices() {
            MAX_LABELS
        } else {
            keys.len().max(1)
        };
        for batch in keys.chunks(size) {
            let options = self.select.selected_options(context, batch).await?;
            let mut enabled = enabled_labels(&options);
            // An overridden option source cannot grant access to a related record.
            if (self.select.relationship.custom_options || self.custom_labels)
                && let Some(association) = &self.select.field.association
            {
                let authorized = association.option_labels(context, batch).await?;
                let allowed = enabled_labels(&authorized);
                enabled.retain(|key, _| allowed.contains_key(key));
            }
            for key in batch {
                if let Some(label) = enabled.get(key) {
                    labels.insert((*key).to_owned(), serde_json::to_value(label)?);
                }
            }
        }
        Ok(labels)
    }

    async fn records(
        self: Arc<Self>,
        context: Context,
        arguments: Map<String, Value>,
    ) -> laravel::Result<Value> {
        let multiple = self.select.multiple.resolve(&context).await?;
        let action = self.action(&context).await?;
        if action.trigger_modal(&context, true).await?.is_none() {
            return Err(laravel::abort(403));
        }
        let maximum = if multiple {
            let limit = self
                .select
                .item_count
                .max
                .resolve(&context)
                .await?
                .filter(|n| *n > 0)
                .map(|n| n as usize);
            if self.has_remote_choices() {
                Some(limit.unwrap_or(MAX_LABELS).min(MAX_LABELS))
            } else {
                limit
            }
        } else {
            Some(1)
        };
        let mut initial = Vec::new();
        if arguments.get("initialize") == Some(&Value::Bool(true)) {
            let value = context.get(&self.select.field.name);
            let keys = Select::values(&value);
            if let Some(limit) = maximum
                && keys.len() > limit
            {
                return Err(selection_limit(limit));
            }
            initial = keys.into_iter().map(str::to_owned).collect();
        }
        let source = match (&self.source, &self.select.field.association) {
            (Some(load), Some(association)) => Some(
                load(
                    association.clone(),
                    context.with_state(context.state().snapshot()),
                )
                .await?,
            ),
            _ => None,
        };
        let Value::Object(settings) = self.arguments.resolve(&context).await? else {
            return Err(laravel::Error::msg("table_arguments() requires an object"));
        };
        let table_context = context.with_arguments(settings);
        let field = self.clone();
        let picker = Picker {
            maximum,
            initial,
            source,
            labels: Box::new(move |keys| {
                let field = field.clone();
                let context = context.clone();
                Box::pin(async move {
                    field
                        .labels(
                            &context,
                            &keys.iter().map(String::as_str).collect::<Vec<_>>(),
                        )
                        .await
                })
            }),
        };
        self.table.as_ref().expect("validated table")(table_context, arguments, picker).await
    }
}

impl fmt::Debug for ModalTableSelect {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ModalTableSelect")
            .field("select", &self.select)
            .finish_non_exhaustive()
    }
}

impl Field for ModalTableSelect {
    fn base(&self) -> &FieldBase {
        self.select.base()
    }
    fn base_mut(&mut self) -> &mut FieldBase {
        self.select.base_mut()
    }
    fn configure(&mut self) {
        self.select.configure();
    }
    fn depends_on_sibling_items(&self) -> bool {
        self.select.depends_on_sibling_items()
    }
    fn has_fixed_default(&self) -> bool {
        self.select.has_fixed_default()
    }
    fn has_default(&self) -> bool {
        self.select.has_default()
    }
    fn requires_value(&self) -> bool {
        self.select.requires_value()
    }
    fn json_schema(&self, required: bool) -> Value {
        self.select.json_schema(required)
    }
    fn inspected_settings(&self) -> Vec<(&'static str, &Prop<bool>)> {
        self.select.inspected_settings()
    }
    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        self.select.default_state(context)
    }
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.select.browser_state(context, value)
    }
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.select.submitted_state(context, value)
    }
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        self.select.submit_value(context, value)
    }
    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        self.select.validate_state(context, value, field)
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let labels = if field.relationship_over_limit() {
                Map::new()
            } else {
                let state = context.state().get(field.state_path());
                let mut values = Select::values(&state);
                if self.has_remote_choices() {
                    values = first_unique_values(values);
                }
                self.labels(context, &values).await?
            };
            let multiple = self.select.multiple.resolve(context).await?;
            let mut props = Props::new()
                .resolved("multiple", multiple, &self.select.multiple, context)
                .insert("optionLabels", labels)
                .insert("placeholder", Value::Null)
                .insert("badgeColor", Value::Null);
            props = match &self.badge {
                Some(badge) => props.prop("badge", badge, context).await?,
                None => props.resolved("badge", multiple, &self.select.multiple, context),
            };
            if let Some(placeholder) = &self.select.placeholder {
                props = props
                    .prop_map("placeholder", placeholder, context, non_empty)
                    .await?;
            }
            if let Some(color) = &self.badge_color {
                props = props.prop("badgeColor", color, context).await?;
            }
            if !field.disabled || field.disabled_when.is_some() {
                let action = self.action(context).await?;
                if let Some(modal) = action.trigger_modal(context, false).await? {
                    props = props
                        .insert("selectAction", action.trigger_props(context).await?)
                        .insert("modal", modal.props(context).await?.values);
                }
            }
            Ok(props)
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let field = Arc::new(self.clone());
        let mut read =
            Method::new(move |context, arguments| field.clone().records(context, arguments));
        // A picker changes its private selection, never the host form. Disabled owners block it.
        read.mode = MethodMode::Isolated;
        BTreeMap::from([("getRecords".to_owned(), read)])
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = self.select.validate().err().unwrap_or_default();
        if self.table.is_none() {
            problems.push("a modal table select requires table_configuration()".to_owned());
        }
        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }
}
