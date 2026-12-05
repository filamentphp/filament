use serde_json::Value;

use super::{FormState, Select, TextInput};

#[derive(Clone)]
pub(crate) enum Field {
    TextInput(TextInput),
    Select(Select),
}

impl Field {
    pub(crate) fn name(&self) -> &str {
        match self {
            Field::TextInput(input) => &input.name,
            Field::Select(select) => &select.name,
        }
    }

    pub(super) fn is_disabled(&self) -> bool {
        match self {
            Field::TextInput(input) => input.disabled,
            Field::Select(select) => select.disabled,
        }
    }

    pub(super) fn default(&self) -> Value {
        match self {
            Field::TextInput(input) => Value::String(input.default.clone().unwrap_or_default()),
            Field::Select(select) if select.multiple => Value::Array(Vec::new()),
            Field::Select(select) => select.default.clone().map_or(Value::Null, Value::String),
        }
    }

    /// The validation message for `value`, or `None` when it's valid.
    pub(super) async fn validate(&self, value: &Value, state: &FormState) -> laravel::Result<Option<String>> {
        match self {
            Field::TextInput(input) => Ok(input.validate(value)),
            Field::Select(select) => select.validate(value, state).await,
        }
    }

    pub(crate) async fn props(&self, state: &FormState) -> laravel::Result<(&'static str, Value)> {
        match self {
            Field::TextInput(input) => Ok(("text-input", input.props())),
            Field::Select(select) => Ok(("select", select.props(state).await?)),
        }
    }
}
