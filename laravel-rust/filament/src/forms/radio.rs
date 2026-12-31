use std::collections::BTreeMap;

use serde_json::{Value, json};

use super::option_disabling::{DisableOptionWhen, OptionDisabling};
use super::select::{boolean_text, fixed_values, submitted_choice};
use super::{
    BoxFuture, Field, FieldBase, FieldName, ResolvedField, SelectOption, SelectOptionLabel, to_text,
};
use crate::expression::Node;
use crate::props::{Prop, Props};
use crate::schemas::Responsive;
use crate::{Attribute, Attributes, Context, GridDirection};

const OPTION_ERROR: &str = "radio options cannot contain groups or empty values";

impl<K: Into<String>, L: Into<SelectOptionLabel>, const N: usize> From<[(K, L); N]>
    for Prop<BTreeMap<String, SelectOptionLabel>>
{
    fn from(descriptions: [(K, L); N]) -> Self {
        Self::fixed(
            descriptions
                .into_iter()
                .map(|(value, description)| (value.into(), description.into()))
                .collect(),
        )
    }
}

impl From<BTreeMap<String, SelectOptionLabel>> for Prop<BTreeMap<String, SelectOptionLabel>> {
    fn from(descriptions: BTreeMap<String, SelectOptionLabel>) -> Self {
        Self::fixed(descriptions)
    }
}

/// A group of radio buttons for choosing one option.
#[derive(Clone, Debug)]
pub struct Radio {
    field: FieldBase,
    options: Prop<Vec<SelectOption>>,
    boolean_labels: Option<(Prop<String>, Prop<String>)>,
    descriptions: Prop<BTreeMap<String, SelectOptionLabel>>,
    disabling: OptionDisabling,
    inline: Prop<bool>,
    cards: Prop<bool>,
    columns: Responsive<usize>,
    grid_direction: Option<Prop<GridDirection>>,
}

field_builders!(Radio);

impl Radio {
    /// Creates a radio group for the form value `name`, with no option selected.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("radio", name),
            options: Prop::fixed(Vec::new()),
            boolean_labels: None,
            descriptions: Prop::fixed(BTreeMap::new()),
            disabling: OptionDisabling::default(),
            inline: false.into(),
            cards: false.into(),
            columns: Responsive::default(),
            grid_direction: None,
        }
    }

    /// Creates a radio group for the form value that `case` describes, with the attribute's label,
    /// rules and options. Settings you call afterwards replace the attribute's, and `rules()` adds
    /// to its rules.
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

    /// Creates a radio group for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes, with the attribute's
    /// options. Its state path is `pivot.` and the attribute's name.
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

    /// Sets the choices as `(value, label)` pairs or individual [`SelectOption`]s. Replaces
    /// [`boolean()`](Self::boolean) and submits the option's own value after validating its text.
    #[must_use]
    pub fn options(mut self, options: impl Into<Prop<Vec<SelectOption>>>) -> Self {
        self.options = options.into();
        self.boolean_labels = None;
        self
    }

    /// Replaces the options with Yes and No, submitting `true`, `false` or `null`.
    #[must_use]
    pub fn boolean(mut self) -> Self {
        self.options = Prop::fixed(Vec::new());
        self.boolean_labels = Some((
            Prop::translated("filament-forms::components.radio.boolean.true"),
            Prop::translated("filament-forms::components.radio.boolean.false"),
        ));
        self
    }

    /// Replaces the Yes label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_true_label(mut self, label: impl Into<String>) -> Self {
        if let Some((yes, _)) = &mut self.boolean_labels {
            *yes = Prop::fixed(label.into());
        }
        self
    }

    /// Replaces the No label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_false_label(mut self, label: impl Into<String>) -> Self {
        if let Some((_, no)) = &mut self.boolean_labels {
            *no = Prop::fixed(label.into());
        }
        self
    }

    /// Sets text or [`HtmlString`](crate::HtmlString) descriptions by option value.
    #[must_use]
    pub fn descriptions(
        mut self,
        descriptions: impl Into<Prop<BTreeMap<String, SelectOptionLabel>>>,
    ) -> Self {
        self.descriptions = descriptions.into();
        self
    }

    /// The supporting text for an option value, if configured.
    ///
    /// # Errors
    ///
    /// Returns an error if the descriptions cannot be resolved.
    pub async fn description(
        &self,
        value: &str,
        context: &Context,
    ) -> laravel::Result<Option<SelectOptionLabel>> {
        let mut descriptions = self.descriptions.resolve(context).await?;
        if !descriptions.is_empty() {
            return Ok(descriptions.remove(value));
        }
        Ok(self
            .options
            .resolve(context)
            .await?
            .into_iter()
            .find(|option| option.value == value)
            .and_then(|mut option| {
                option.resolve_variant();
                option.description
            }))
    }

    /// Whether an option value has supporting text.
    ///
    /// # Errors
    ///
    /// Returns an error if the descriptions cannot be resolved.
    pub async fn has_description(&self, value: &str, context: &Context) -> laravel::Result<bool> {
        Ok(self.description(value, context).await?.is_some())
    }

    /// Sets whether the options sit beside one another instead of in a grid.
    #[must_use]
    pub fn inline(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.inline = inline.into();
        self
    }

    /// Sets whether each option appears as a card.
    #[must_use]
    pub fn cards(mut self, cards: impl Into<Prop<bool>>) -> Self {
        self.cards = cards.into();
        self
    }

    /// Sets how many columns of options to show, as in [`Schema::columns`](crate::Schema::columns).
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.columns.merge_columns(columns.into());
        self
    }

    /// Sets how to fill the grid, down each column by default.
    #[must_use]
    pub fn grid_direction(mut self, direction: impl Into<Prop<GridDirection>>) -> Self {
        self.grid_direction = Some(direction.into());
        self
    }

    /// Restores the default column order.
    #[must_use]
    pub fn without_grid_direction(mut self) -> Self {
        self.grid_direction = None;
        self
    }

    /// Disables options based on the field context, exact option value and plain text label.
    /// Pass `true` to disable all options or `false` to remove previous conditions.
    #[must_use]
    pub fn disable_option_when(mut self, disable: impl Into<DisableOptionWhen>) -> Self {
        self.disabling.disable_when(disable);
        self
    }

    /// Adds another condition instead of replacing earlier [`disable_option_when()`](Self::disable_option_when) calls.
    #[must_use]
    pub fn merge_disable_option_when(mut self, disable: impl Into<DisableOptionWhen>) -> Self {
        self.disabling.merge(disable.into());
        self
    }

    /// Makes the field live and distinct, disabling choices taken in other repeater items.
    #[must_use]
    pub fn disable_options_when_selected_in_sibling_repeater_items(mut self) -> Self {
        self.disabling.siblings = true;
        self.distinct().live(true)
    }

    /// Makes the field live and distinct while `condition` holds, clearing the same choice
    /// in other repeater items when the user selects it here.
    #[must_use]
    pub fn fix_indistinct_state(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.disabling
            .fix_indistinct_state(&mut self.field, condition.clone());
        self.live(condition)
    }

    /// The first enabled label for each value in the current field context.
    ///
    /// # Errors
    ///
    /// Returns a callback's error or an error for grouped options.
    pub async fn enabled_options(
        &self,
        context: &Context,
    ) -> laravel::Result<BTreeMap<String, SelectOptionLabel>> {
        let mut enabled = BTreeMap::new();
        for option in self.loaded_options(context).await? {
            if !option.disabled {
                enabled.entry(option.value).or_insert(option.label);
            }
        }
        Ok(enabled)
    }

    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        let options = if let Some((yes, no)) = &self.boolean_labels {
            vec![
                SelectOption::new("1", yes.resolve(context).await?),
                SelectOption::new("0", no.resolve(context).await?),
            ]
        } else {
            self.options.resolve(context).await?
        };
        if options.iter().any(invalid_option) {
            return Err(laravel::Error::msg(OPTION_ERROR));
        }
        self.disabling
            .apply(context, &self.field.name, options)
            .await
    }
}

impl Field for Radio {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn supports_local_items(&self) -> bool {
        self.options.is_local()
            && self.disabling.is_local()
            && self.descriptions.is_local()
            && self.inline.is_local()
            && self.cards.is_local()
            && self.grid_direction.as_ref().is_none_or(Prop::is_local)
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

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let options = self.loaded_options(context).await?;
            let mut props = if self.disabling.configured() {
                Props::new().insert("options", options)
            } else {
                Props::new().resolved("options", options, &self.options, context)
            };
            if !self.columns.is_default() {
                props = props.insert("columns", &self.columns);
            }
            if let Some(direction) = &self.grid_direction {
                props = props.prop("gridDirection", direction, context).await?;
            }
            props
                .prop("descriptions", &self.descriptions, context)
                .await?
                .prop("inline", &self.inline, context)
                .await?
                .prop("cards", &self.cards, context)
                .await
        })
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Bool(_) if self.boolean_labels.is_some() => boolean_text(value),
                Value::String(text) if !text.is_empty() => Value::String(text),
                Value::Number(_) | Value::Bool(_) => to_text(value),
                _ => Value::Null,
            })
        })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(if value == "" { Value::Null } else { value }) })
    }

    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match (self.boolean_labels.is_some(), value.as_str()) {
                (true, Some("1")) => Value::Bool(true),
                (true, Some("0")) => Value::Bool(false),
                (false, Some(_)) => submitted_choice(value, self.loaded_options(context).await?),
                _ => value,
            })
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if value.is_null() || value == "" {
                return Ok(field.required_error(&Value::Null));
            }
            if let Some(value) = value.as_str()
                && self.enabled_options(context).await?.contains_key(value)
            {
                return Ok(None);
            }
            Ok(Some(field.validation_message(
                "in",
                "The selected :attribute is invalid.",
            )))
        })
    }

    fn json_schema(&self, _: bool) -> Value {
        let mut schema = json!({"type": "string"});
        if let Some(values) = fixed_values(
            self.options.value().map(Vec::as_slice),
            self.boolean_labels.is_some(),
        ) {
            schema["enum"] = json!(values);
        }
        schema
    }

    fn validate(&self) -> Result<(), Vec<String>> {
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
            return Err(vec![OPTION_ERROR.to_owned()]);
        }
        Ok(())
    }
}

fn invalid_option(option: &SelectOption) -> bool {
    option.options.is_some() || option.value.is_empty()
}

// The browser can follow a different branch without asking the server for new options.
fn has_invalid_option(node: &Node) -> bool {
    match node {
        Node::Value(Value::Array(options)) => options
            .iter()
            .any(|option| option.get("options").is_some() || option["value"] == ""),
        Node::If(_, then, otherwise) => has_invalid_option(then) || has_invalid_option(otherwise),
        Node::Switch {
            cases, otherwise, ..
        } => {
            cases.iter().any(|(_, then)| has_invalid_option(then)) || has_invalid_option(otherwise)
        }
        _ => false,
    }
}
