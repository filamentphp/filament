#[cfg(feature = "database")]
mod relationship;

use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt;

use serde_json::{Map, Value, json};

use super::item_actions::{ActionCustomization, Customize, RepeaterActionCustomizer};
use super::item_count::ItemCount;
use super::option_builders::{grid_props, has_invalid_option, invalid_option, option_builders};
use super::option_disabling::OptionDisabling;
use super::select::fixed_values;
use super::{
    BoxFuture, Field, FieldBase, FieldName, ResolvedField, SelectDefault, SelectOption,
    SelectOptionLabel, to_text,
};
use crate::actions::Action;
use crate::props::{Prop, Props};
use crate::schemas::{Component, CustomComponent, Method, Responsive};
use crate::{Attribute, Attributes, Context, GridDirection};

const OPTION_ERROR: &str = "checkbox list options cannot contain groups or empty values";
const SEARCH_PROMPT: &str = "filament-forms::components.select.search_prompt";
const NO_SEARCH_RESULTS_MESSAGE: &str =
    "filament-forms::components.select.no_search_results_message";
const SELECT_ALL_LABEL: &str = "filament-forms::components.checkbox_list.actions.select_all.label";
const DESELECT_ALL_LABEL: &str =
    "filament-forms::components.checkbox_list.actions.deselect_all.label";

/// Checkboxes for choosing several options. Its state is a list of option values.
#[derive(Clone)]
pub struct CheckboxList {
    field: FieldBase,
    options: Prop<Vec<SelectOption>>,
    descriptions: Prop<BTreeMap<String, SelectOptionLabel>>,
    disabling: OptionDisabling,
    columns: Responsive<usize>,
    grid_direction: Option<Prop<GridDirection>>,
    searchable: Prop<bool>,
    search_prompt: Prop<String>,
    no_search_results_message: Prop<String>,
    bulk_toggleable: Prop<bool>,
    select_all_action: ActionCustomization,
    deselect_all_action: ActionCustomization,
    item_count: ItemCount,
    #[cfg(feature = "database")]
    relationship: Box<super::select::relationship::Settings>,
}

field_builders!(@common CheckboxList, attribute_only);
option_builders!(CheckboxList);

impl CheckboxList {
    /// Creates a checkbox list for the form value `name`, with no option checked.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("checkbox-list", name),
            options: Prop::fixed(Vec::new()),
            descriptions: Prop::fixed(BTreeMap::new()),
            disabling: OptionDisabling::default(),
            columns: Responsive::default(),
            grid_direction: None,
            searchable: false.into(),
            search_prompt: Prop::translated(SEARCH_PROMPT),
            no_search_results_message: Prop::translated(NO_SEARCH_RESULTS_MESSAGE),
            bulk_toggleable: false.into(),
            select_all_action: ActionCustomization::Default,
            deselect_all_action: ActionCustomization::Default,
            item_count: ItemCount::default(),
            #[cfg(feature = "database")]
            relationship: Box::default(),
        }
    }

    /// Creates a checkbox list for the form value that `case` describes, with the attribute's
    /// label, rules and options. Settings you call afterwards replace the attribute's, and
    /// `rules()` adds to its rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let field = super::from_attribute(case, Self::new);
        match field
            .field
            .attribute_case()
            .and_then(Attribute::option_list)
            .cloned()
        {
            Some(options) => field.options(options),
            None => field,
        }
    }

    /// Creates a checkbox list for a value stored on the link to the owner of a related record
    /// action, as [`from_pivot_attribute`](super::from_pivot_attribute) describes, with the
    /// attribute's options. Its state path is `pivot.` and the attribute's name.
    ///
    /// # Panics
    /// Panics unless the attribute defines its options, since the field's subject is the related
    /// record, not the link.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        let field = super::from_pivot_attribute(case, Self::new);
        let attribute = field.field.attribute_case().expect("a pivot attribute");
        let options = attribute.option_list().cloned().unwrap_or_else(|| {
            panic!(
                "define the options of pivot attribute [{}] on the attribute",
                attribute.name()
            )
        });
        field.options(options)
    }

    /// Sets the choices as `(value, label)` pairs, individual [`SelectOption`]s or an enum's
    /// variants, such as `Label::VARIANTS`, a closure that loads them from the [`Context`], or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Replaces a
    /// relationship's options, and submits each chosen option's own value after validating its
    /// text.
    #[must_use]
    pub fn options(mut self, options: impl Into<Prop<Vec<SelectOption>>>) -> Self {
        #[cfg(feature = "database")]
        {
            self.relationship.custom_options = true;
        }
        self.options = options.into();
        self
    }

    /// Sets the options the field starts with when the form has none: a list of option values,
    /// such as `["bug", "feature"]`, a closure, or an expression.
    #[must_use]
    pub fn default<Kind>(mut self, value: impl Into<SelectDefault<Kind>>) -> Self {
        self.field.default = Some(Box::new(value.into().into_prop()));
        self
    }

    /// Sets whether a search input filters the options by label and description, ignoring case
    /// and accents.
    #[must_use]
    pub fn searchable(mut self, searchable: impl Into<Prop<bool>>) -> Self {
        self.searchable = searchable.into();
        self
    }

    /// Sets the search input's placeholder and accessible name, "Start typing to search" by
    /// default. Like the other message, it takes text, a closure or an
    /// [`Expression`](crate::expression::Expression), and a blank text keeps the default.
    #[must_use]
    pub fn search_prompt(mut self, message: impl Into<Prop<String>>) -> Self {
        self.search_prompt = message.into().or_translated_if_blank(SEARCH_PROMPT);
        self
    }

    /// Sets the message shown when no option matches the search, "No options match your
    /// search." by default.
    #[must_use]
    pub fn no_search_results_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.no_search_results_message = message
            .into()
            .or_translated_if_blank(NO_SEARCH_RESULTS_MESSAGE);
        self
    }

    /// Sets whether buttons check or uncheck every enabled option the search shows.
    #[must_use]
    pub fn bulk_toggleable(mut self, toggleable: impl Into<Prop<bool>>) -> Self {
        self.bulk_toggleable = toggleable.into();
        self
    }

    /// Customizes the select all button with a closure that receives the default action and
    /// returns it, or an async closure that also receives the [`Context`] and returns the action
    /// or another component. The browser still checks the options, so the action can't open a
    /// modal. Calling it again replaces an earlier customization, and `true` restores the
    /// default button.
    #[must_use]
    pub fn select_all_action<Kind>(
        mut self,
        customize: impl Into<RepeaterActionCustomizer<Kind>>,
    ) -> Self {
        self.select_all_action = customize.into().into_customization();
        self
    }

    /// Customizes the deselect all button, as
    /// [`select_all_action()`](Self::select_all_action) does.
    #[must_use]
    pub fn deselect_all_action<Kind>(
        mut self,
        customize: impl Into<RepeaterActionCustomizer<Kind>>,
    ) -> Self {
        self.deselect_all_action = customize.into().into_customization();
        self
    }

    /// Sets the fewest options the user must check, such as `1`, a closure that returns `None`
    /// for no minimum, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows. An empty list fails it even when the field isn't
    /// [`required()`](Self::required). Its message is `min` in
    /// [`validation_messages()`](Self::validation_messages), in which `:min` is the minimum.
    #[must_use]
    pub fn min_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.min = count.into();
        self
    }

    /// Sets the most options the user may check, such as `3`, a closure that returns `None` for
    /// no maximum, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows. At the maximum, the user can't check the other options, and the server rejects
    /// more whatever the browser sends. Its message is `max` in
    /// [`validation_messages()`](Self::validation_messages), in which `:max` is the maximum.
    #[must_use]
    pub fn max_items(mut self, count: impl Into<Prop<Option<u32>>>) -> Self {
        self.item_count.max = count.into();
        self
    }

    /// The options before disabling, with their descriptions: a relationship's authorized
    /// records, or the configured options.
    async fn described_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        #[cfg(feature = "database")]
        if let Some(association) = &self.field.association
            && association.lists_options()
        {
            return Ok(association
                .listed_options(context)
                .await?
                .unwrap_or_default());
        }
        self.options.resolve(context).await
    }

    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        let options = self.described_options(context).await?;
        if options.iter().any(invalid_option) {
            return Err(laravel::Error::msg(OPTION_ERROR));
        }
        self.disabling
            .apply(context, &self.field.name, options)
            .await
    }

    fn lists_relationship_options(&self) -> bool {
        #[cfg(feature = "database")]
        return self.relationship.has_binding() && !self.relationship.custom_options;
        #[cfg(not(feature = "database"))]
        false
    }

    /// A customized select all or deselect all button, which still checks the options in the
    /// browser.
    fn bulk_toggle_slot(
        operation: &'static str,
        label: &'static str,
        customize: Customize,
    ) -> Component {
        let slot = format!("{operation}Button");
        CustomComponent::new("slot", json!({ "slot": slot }))
            .key(format!("@{slot}"))
            .small_action_triggers(&slot)
            .with_item_context()
            .schema(move |context: Context| {
                let customize = customize.clone();
                async move {
                    let action = Action::new("button")
                        .label(Prop::translated(label))
                        // The browser checks the options, so it never calls this handler.
                        .repeater_action(
                            Method::write(|_: Context, _: Map<String, Value>| async { Ok(false) }),
                            operation,
                        );
                    Ok(vec![customize.apply(context, action).await?])
                }
            })
            .into()
    }
}

impl fmt::Debug for CheckboxList {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("CheckboxList")
            .field("field", &self.field)
            .field("options", &self.options)
            .field("descriptions", &self.descriptions)
            .field("searchable", &self.searchable)
            .field("bulk_toggleable", &self.bulk_toggleable)
            .finish_non_exhaustive()
    }
}

impl Field for CheckboxList {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn configure(&mut self) {
        #[cfg(feature = "database")]
        self.configure_relationship();
    }

    fn supports_local_items(&self) -> bool {
        !self.lists_relationship_options()
            && self.options.is_local()
            && self.disabling.is_local()
            && self.descriptions.is_local()
            && self.grid_direction.as_ref().is_none_or(Prop::is_local)
            && self.searchable.is_local()
            && self.search_prompt.is_local()
            && self.no_search_results_message.is_local()
            && self.bulk_toggleable.is_local()
            && !matches!(self.select_all_action, ActionCustomization::Customized(_))
            && !matches!(self.deselect_all_action, ActionCustomization::Customized(_))
            && self.item_count.min.is_local()
            && self.item_count.max.is_local()
    }

    fn depends_on_sibling_items(&self) -> bool {
        self.disabling.siblings
    }

    fn has_fixed_default(&self) -> bool {
        self.field
            .default
            .as_ref()
            .is_none_or(|default| default.value().is_some())
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let props = if field.relationship_over_limit() {
                Props::new().insert("options", Vec::<SelectOption>::new())
            } else {
                let options = self.loaded_options(context).await?;
                if self.disabling.configured() || self.lists_relationship_options() {
                    Props::new().insert("options", options)
                } else {
                    Props::new().resolved("options", options, &self.options, context)
                }
            };
            let props = grid_props(props, &self.columns, self.grid_direction.as_ref(), context)
                .await?
                .prop("descriptions", &self.descriptions, context)
                .await?
                .prop("searchable", &self.searchable, context)
                .await?
                .prop("searchPrompt", &self.search_prompt, context)
                .await?
                .prop(
                    "noSearchResultsMessage",
                    &self.no_search_results_message,
                    context,
                )
                .await?
                .prop("bulkToggleable", &self.bulk_toggleable, context)
                .await?;
            self.item_count.props(props, context).await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        self.browser_state(context, Value::Null)
    }

    /// A list of values, each filled number or boolean as its option's text and each repeated
    /// text once. A single value becomes a list of it. Other items are left for validation to
    /// reject.
    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let items = match value {
                Value::Null => Vec::new(),
                Value::String(text) if text.is_empty() => Vec::new(),
                Value::Array(items) => items,
                value => vec![value],
            };
            let mut seen = HashSet::new();
            Ok(Value::Array(
                items
                    .into_iter()
                    .map(to_text)
                    .filter(|item| match item {
                        Value::String(text) => seen.insert(text.clone()),
                        _ => true,
                    })
                    .collect(),
            ))
        })
    }

    /// A list the browser still holds as `null` submits an empty list.
    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(if value.is_null() {
                Value::Array(Vec::new())
            } else {
                value
            })
        })
    }

    /// Each chosen value becomes its option's [`SelectOption::key`], such as a number or an
    /// enum's variant. It converts after validation, so rules compare the text the browser holds.
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let Value::Array(items) = value else {
                return Ok(value);
            };
            if items.is_empty() {
                return Ok(Value::Array(items));
            }

            // An enabled option wins a shared value, but a field submitted while disabled can
            // hold a disabled option's value without validation.
            let mut options = self.loaded_options(context).await?;
            options.sort_by_key(|option| option.disabled);
            let mut keys = HashMap::new();
            for option in options {
                keys.entry(option.value).or_insert(option.key);
            }

            Ok(Value::Array(
                items
                    .into_iter()
                    .map(|item| match item.as_str().and_then(|text| keys.get(text)) {
                        Some(key) => key.clone(),
                        None => item,
                    })
                    .collect(),
            ))
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let invalid = || {
                Ok(Some(field.validation_message(
                    "in",
                    "The selected :attribute is invalid.",
                )))
            };
            let values = match value {
                Value::Null => &[][..],
                Value::Array(values) => values.as_slice(),
                _ => return invalid(),
            };

            if values.is_empty() {
                return match field.required_error(&Value::Null) {
                    Some(required) => Ok(Some(required)),
                    None => self.item_count.error(context, field, 0).await,
                };
            }

            let enabled = self.enabled_options(context).await?;

            // More values than enabled options can't all be distinct choices.
            if values.len() > enabled.len() {
                return invalid();
            }

            let mut seen = HashSet::new();
            for item in values {
                if !item.as_str().is_some_and(|text| seen.insert(text)) {
                    return invalid();
                }
            }

            if let Some(error) = self.item_count.error(context, field, values.len()).await? {
                return Ok(Some(error));
            }

            if seen.iter().all(|value| enabled.contains_key(*value)) {
                Ok(None)
            } else {
                invalid()
            }
        })
    }

    /// A fixed minimum number of items rejects a missing value.
    fn requires_value(&self) -> bool {
        self.item_count
            .min
            .value()
            .copied()
            .flatten()
            .is_some_and(|min| min > 0)
    }

    /// Lists fixed options. A required checkbox list needs at least one.
    fn json_schema(&self, required: bool) -> Value {
        let mut value = json!({"type": "string"});
        if !self.lists_relationship_options()
            && let Some(values) = fixed_values(self.options.value().map(Vec::as_slice), false)
        {
            value["enum"] = json!(values);
        }

        let mut schema = json!({"type": "array", "items": value, "uniqueItems": true});
        let min = self.item_count.min.value().copied().flatten().unwrap_or(0);
        let min = min.max(u32::from(required));
        if min > 0 {
            schema["minItems"] = json!(min);
        }
        if let Some(max) = self.item_count.max.value().copied().flatten() {
            schema["maxItems"] = json!(max);
        }
        schema
    }

    fn slots(&self, _: &Context, item: Option<(&str, usize, usize)>) -> Vec<Component> {
        if item.is_some() {
            return Vec::new();
        }
        [
            ("selectAll", SELECT_ALL_LABEL, &self.select_all_action),
            ("deselectAll", DESELECT_ALL_LABEL, &self.deselect_all_action),
        ]
        .into_iter()
        .filter_map(|(operation, label, customization)| match customization {
            ActionCustomization::Customized(customize) => {
                Some(Self::bulk_toggle_slot(operation, label, customize.clone()))
            }
            _ => None,
        })
        .collect()
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = Vec::new();

        #[cfg(feature = "database")]
        if self.relationship.requires_relationship() {
            problems.push("relationship option settings require relationship() or relationship_without_title()".to_owned());
        }

        if self
            .options
            .value()
            .is_some_and(|options| options.iter().any(invalid_option))
            || self
                .options
                .expression_node_at(&[])
                .as_ref()
                .is_some_and(has_invalid_option)
        {
            problems.push(OPTION_ERROR.to_owned());
        }

        for (customization, method) in [
            (&self.select_all_action, "select_all_action"),
            (&self.deselect_all_action, "deselect_all_action"),
        ] {
            if matches!(customization, ActionCustomization::Removed) {
                problems.push(format!(
                    "its {method}() is false, which can't remove the button; use bulk_toggleable(false) to hide it, or true to restore the default"
                ));
            }
        }

        problems.extend(self.item_count.problems());

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }
}
