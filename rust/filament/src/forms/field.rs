use std::collections::BTreeMap;

use serde_json::{Value, json};

use super::{AfterStateUpdated, FormState, Select, TextInput, default_label};
use crate::Context;
use crate::schema::Method;

/// What every field has, whatever its type, and the builder methods that set it, which
/// [`field_builders!`](super::field_builders) adds to each field.
#[derive(Clone, Debug)]
pub(crate) struct FieldBase {
    pub(crate) name: String,
    pub(crate) label: String,
    pub(crate) helper_text: Option<String>,
    pub(crate) required: bool,
    pub(crate) disabled: bool,
    pub(crate) after_state_updated: Option<AfterStateUpdated>,
}

impl FieldBase {
    /// A field for the form value `name`, labelled from its name until it gets a label.
    pub(crate) fn new(name: String) -> Self {
        Self {
            label: default_label(&name),
            name,
            helper_text: None,
            required: false,
            disabled: false,
            after_state_updated: None,
        }
    }
}

#[derive(Clone, Debug)]
pub(crate) enum Field {
    TextInput(TextInput),
    Select(Select),
}

impl Field {
    /// What the field has in common with every other field.
    fn base(&self) -> &FieldBase {
        match self {
            Field::TextInput(input) => &input.field,
            Field::Select(select) => &select.field,
        }
    }

    pub(crate) fn name(&self) -> &str {
        &self.base().name
    }

    pub(super) fn is_disabled(&self) -> bool {
        self.base().disabled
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

    /// Whether the field has methods that its React component calls.
    pub(crate) fn has_methods(&self) -> bool {
        !self.methods().is_empty()
    }

    /// The methods that the field's React component calls, by name: its own, and for every
    /// enabled field with an `after_state_updated()` hook, `afterStateUpdated`, which the user
    /// can't trigger on a disabled one.
    pub(crate) fn methods(&self) -> BTreeMap<String, Method> {
        let mut methods = match self {
            Field::TextInput(_) => BTreeMap::new(),
            Field::Select(select) => select.methods(),
        };
        let base = self.base();
        methods.extend(AfterStateUpdated::methods(
            base.after_state_updated.as_ref().filter(|_| !base.disabled),
        ));
        methods
    }

    /// What's wrong with the field's setup, given the names of its form's fields.
    pub(super) fn problems(&self, field_names: &[&str]) -> Vec<String> {
        match self {
            Field::TextInput(_) => Vec::new(),
            Field::Select(select) => select.problems(field_names),
        }
    }

    pub(crate) async fn props(&self, context: &Context, state: &FormState) -> laravel::Result<(&'static str, Value)> {
        let (kind, mut props) = match self {
            Field::TextInput(input) => ("text-input", input.props()),
            Field::Select(select) => ("select", select.props(context, state).await?),
        };
        let base = self.base();

        if let Value::Object(props) = &mut props {
            props.extend([
                ("name".to_owned(), json!(base.name)),
                ("label".to_owned(), json!(base.label)),
                ("helperText".to_owned(), json!(base.helper_text)),
                ("required".to_owned(), json!(base.required)),
                ("disabled".to_owned(), json!(base.disabled)),
                (
                    "afterStateUpdated".to_owned(),
                    json!(base.after_state_updated.is_some() && !base.disabled),
                ),
            ]);
        }

        Ok((kind, props))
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
