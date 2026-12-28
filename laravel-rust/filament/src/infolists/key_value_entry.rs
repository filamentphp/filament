use serde_json::{Value, json};

use super::Entry;
use crate::props::{Prop, Props, browser_number};
use crate::schemas::{Component, CustomComponent};
use crate::{Attributes, Context};

const KEY_LABEL: &str = "filament-infolists::components.entries.key_value.columns.key.label";
const VALUE_LABEL: &str = "filament-infolists::components.entries.key_value.columns.value.label";
const PLACEHOLDER: &str = "filament-infolists::components.entries.key_value.placeholder";

/// Displays named values, such as metadata, as a table of keys and their values.
///
/// The state is a JSON object of keys to values, or a list of `{"key": ..., "value": ...}`
/// rows. Rows keep the order of their source. Nested values display as JSON text.
#[derive(Clone, Debug)]
pub struct KeyValueEntry {
    component: Entry,
}

crate::entry_builders!(KeyValueEntry);

impl KeyValueEntry {
    /// The path supplies the default label and selects the values from a JSON subject.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<String>) -> Self {
        Self::custom(path, CustomComponent::new("key-value-entry", ()))
    }

    /// Selects the attribute that `case` describes by its field name, with the attribute's
    /// label.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_entry(Entry::custom_from_attribute(
            case,
            CustomComponent::new("key-value-entry", ()),
        ))
    }

    /// Adds the key-value entry's normalization and presentation settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn custom(path: impl Into<String>, component: CustomComponent) -> Self {
        Self::from_entry(Entry::custom(path, component))
    }

    fn from_entry(component: Entry) -> Self {
        let mut component = component.placeholder(Prop::translated(PLACEHOLDER));
        component.key_value_mut();
        Self { component }
    }

    /// Sets the heading of the key column. Blank text falls back to `Key`.
    #[must_use]
    pub fn key_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.component.key_value_mut().key_label = label.into().or_translated_if_blank(KEY_LABEL);
        self
    }

    /// Sets the heading of the value column. Blank text falls back to `Value`.
    #[must_use]
    pub fn value_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.component.key_value_mut().value_label =
            label.into().or_translated_if_blank(VALUE_LABEL);
        self
    }
}

impl From<KeyValueEntry> for Component {
    fn from(entry: KeyValueEntry) -> Self {
        entry.component.into()
    }
}

#[derive(Clone, Debug)]
pub(super) struct KeyValueSettings {
    key_label: Prop<String>,
    value_label: Prop<String>,
}

impl KeyValueSettings {
    /// Converts a map or a list of rows into ordered rows, or `null` when there are none.
    pub(super) fn normalize(state: Value) -> laravel::Result<Value> {
        let rows = match state {
            Value::Null => return Ok(Value::Null),
            Value::Object(map) => map
                .into_iter()
                .map(|(key, value)| row(Value::String(key), value))
                .collect::<laravel::Result<Vec<_>>>()?,
            Value::Array(items)
                if !items.is_empty()
                    && items.iter().all(|item| item.is_object() || item.is_array()) =>
            {
                items
                    .into_iter()
                    .map(|item| match item {
                        Value::Object(mut item) => row(
                            item.remove("key").unwrap_or_default(),
                            item.remove("value").unwrap_or_default(),
                        ),
                        _ => row(Value::Null, Value::Null),
                    })
                    .collect::<laravel::Result<Vec<_>>>()?
            }
            Value::Array(items) => items
                .into_iter()
                .enumerate()
                .map(|(index, value)| row(json!(index), value))
                .collect::<laravel::Result<Vec<_>>>()?,
            _ => {
                return Err(laravel::Error::msg(
                    "a key-value entry requires a map of keys to values or a list of rows",
                ));
            }
        };

        Ok(if rows.is_empty() {
            Value::Null
        } else {
            Value::Array(rows)
        })
    }

    pub(super) async fn props(
        &self,
        props: Props,
        context: &Context,
        state: &Value,
    ) -> laravel::Result<Props> {
        let rows = if state.is_array() {
            state.clone()
        } else {
            json!([])
        };

        Ok(props
            .prop("keyLabel", &self.key_label, context)
            .await?
            .prop("valueLabel", &self.value_label, context)
            .await?
            .insert("rows", rows))
    }
}

impl Default for KeyValueSettings {
    fn default() -> Self {
        Self {
            key_label: Prop::translated(KEY_LABEL),
            value_label: Prop::translated(VALUE_LABEL),
        }
    }
}

fn row(key: Value, value: Value) -> laravel::Result<Value> {
    let key = match key {
        Value::String(key) => key,
        Value::Number(number) if number.is_i64() || number.is_u64() => number.to_string(),
        _ => {
            return Err(laravel::Error::msg(
                "each key-value row requires a string or integer key",
            ));
        }
    };
    let value = match value {
        Value::Array(_) | Value::Object(_) => {
            Value::String(whole_floats_as_integers(value).to_string())
        }
        value => browser_number(value),
    };

    Ok(json!({ "key": key, "value": value }))
}

/// Writes `1.0` as `1` in nested JSON, as Laravel PHP and Laravel Go do.
fn whole_floats_as_integers(value: Value) -> Value {
    match value {
        Value::Number(number) => match number.as_f64() {
            #[expect(
                clippy::cast_possible_truncation,
                reason = "the value is a whole number within the `i64` range"
            )]
            Some(float)
                if number.is_f64()
                    && float.fract() == 0.0
                    && float.abs() < 9_223_372_036_854_775_808.0 =>
            {
                Value::from(float as i64)
            }
            _ => Value::Number(number),
        },
        Value::Array(items) => items.into_iter().map(whole_floats_as_integers).collect(),
        Value::Object(map) => Value::Object(
            map.into_iter()
                .map(|(key, value)| (key, whole_floats_as_integers(value)))
                .collect(),
        ),
        value => value,
    }
}
