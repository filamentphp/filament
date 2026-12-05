use serde_json::Value;

use super::{FormState, Select, TextInput};
use crate::Context;

#[derive(Clone, Debug)]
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

    /// A filled value in the type the frontend sends back, so a record's integer ID submits
    /// unchanged and finds its option's label. Other shapes are left for validation to reject.
    pub(super) fn hydrate(&self, value: Value) -> Value {
        match (self, value) {
            (Field::TextInput(_), Value::Number(number)) => Value::String(number.to_string()),
            (Field::Select(select), Value::Null) if select.multiple => Value::Array(Vec::new()),
            (Field::Select(_), Value::Array(values)) => Value::Array(values.into_iter().map(to_string).collect()),
            (Field::Select(_), value) => to_string(value),
            (Field::TextInput(_), value) => value,
        }
    }

    /// The value the submit handler receives: an empty text input's is `null`, as in Filament
    /// PHP, whether or not the app converts empty strings itself.
    pub(super) fn dehydrate(&self, value: Value) -> Value {
        match (self, &value) {
            (Field::TextInput(_), Value::String(text)) if text.is_empty() => Value::Null,
            _ => value,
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
    pub(super) async fn validate(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
    ) -> laravel::Result<Option<String>> {
        match self {
            Field::TextInput(input) => input.validate(value).await,
            Field::Select(select) => select.validate(context, value, state).await,
        }
    }

    /// What's wrong with the field's setup, given the names of its form's fields.
    pub(super) fn problems(&self, field_names: &[&str]) -> Vec<String> {
        match self {
            Field::TextInput(_) => Vec::new(),
            Field::Select(select) => select.problems(field_names),
        }
    }

    pub(crate) async fn props(&self, context: &Context, state: &FormState) -> laravel::Result<(&'static str, Value)> {
        match self {
            Field::TextInput(input) => Ok(("text-input", input.props())),
            Field::Select(select) => Ok(("select", select.props(context, state).await?)),
        }
    }
}

/// A number or boolean as the string a select submits for it.
fn to_string(value: Value) -> Value {
    match value {
        Value::Number(number) => Value::String(number.to_string()),
        Value::Bool(boolean) => Value::String(boolean.to_string()),
        value => value,
    }
}
