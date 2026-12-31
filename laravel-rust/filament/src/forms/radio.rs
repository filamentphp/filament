use std::collections::BTreeMap;

use serde_json::{Value, json};

use super::option_builders::{grid_props, has_invalid_option, invalid_option, option_builders};
use super::option_disabling::OptionDisabling;
use super::select::{boolean_text, fixed_values, submitted_choice};
use super::{
    BoxFuture, Field, FieldBase, FieldName, ResolvedField, SelectOption, SelectOptionLabel, to_text,
};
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
option_builders!(Radio);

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

    async fn described_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        self.options.resolve(context).await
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
            let props = if self.disabling.configured() {
                Props::new().insert("options", options)
            } else {
                Props::new().resolved("options", options, &self.options, context)
            };
            grid_props(props, &self.columns, self.grid_direction.as_ref(), context)
                .await?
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
