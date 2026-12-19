use serde_json::{Value, json};

use super::Entry;
use crate::Context;
use crate::props::{Prop, Props, browser_number};
use crate::schemas::{Component, CustomComponent};

const KEY_LABEL: &str = "Key";
const VALUE_LABEL: &str = "Value";
const PLACEHOLDER: &str = "No entries";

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
        let mut component = Entry::custom(path, CustomComponent::new("key-value-entry", ()))
            .placeholder(PLACEHOLDER);
        component.key_value_mut();
        Self { component }
    }

    /// Sets the heading of the key column. Blank text falls back to `Key`.
    #[must_use]
    pub fn key_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.component.key_value_mut().key_label = label.into().or_if_blank(KEY_LABEL);
        self
    }

    /// Sets the heading of the value column. Blank text falls back to `Value`.
    #[must_use]
    pub fn value_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.component.key_value_mut().value_label = label.into().or_if_blank(VALUE_LABEL);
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

impl Default for KeyValueSettings {
    fn default() -> Self {
        Self {
            key_label: Prop::fixed(KEY_LABEL.to_owned()),
            value_label: Prop::fixed(VALUE_LABEL.to_owned()),
        }
    }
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
                    .map(|item| {
                        let mut item = item.as_object().cloned().unwrap_or_default();
                        let key = item.remove("key").unwrap_or_default();
                        row(key, item.remove("value").unwrap_or_default())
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
        Value::Array(_) | Value::Object(_) => Value::String(value.to_string()),
        value => browser_number(value),
    };

    Ok(json!({ "key": key, "value": value }))
}
