use laravel::validation::{Rule, Rules, ValidationError};
use serde_json::{Map, Value, json};

use super::{Field, FieldBase, non_empty, validation_attribute};
use crate::schema::{Component, Inner};

/// A single-line text field.
#[derive(Clone, Debug)]
pub struct TextInput {
    pub(super) field: FieldBase,
    pub(super) kind: &'static str,
    pub(super) default: Option<String>,
    pub(super) placeholder: Option<String>,
    pub(super) prefix: Option<String>,
    pub(super) suffix: Option<String>,
    pub(super) max_length: Option<usize>,
}

field_builders!(TextInput);

impl TextInput {
    /// Creates a text input for the form value `name`. Until [`TextInput::label`] sets one, its
    /// label comes from the name, so `support_email` is labelled "Support email".
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new(name.into()),
            kind: "text",
            default: None,
            placeholder: None,
            prefix: None,
            suffix: None,
            max_length: None,
        }
    }

    /// Accepts only email addresses, and shows the email keyboard on phones.
    #[must_use]
    pub fn email(mut self) -> Self {
        self.kind = "email";
        self
    }

    /// Sets the value the input starts with when the form has none.
    #[must_use]
    pub fn default(mut self, value: impl Into<String>) -> Self {
        self.default = Some(value.into());
        self
    }

    /// Sets the text shown in the empty input.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<String>) -> Self {
        self.placeholder = non_empty(placeholder.into());
        self
    }

    /// Shows text before the input, such as `https://`.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<String>) -> Self {
        self.prefix = non_empty(prefix.into());
        self
    }

    /// Shows text after the input, such as a unit.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<String>) -> Self {
        self.suffix = non_empty(suffix.into());
        self
    }

    /// Limits the value to this many characters. `0` means no limit.
    #[must_use]
    pub fn max_length(mut self, length: usize) -> Self {
        self.max_length = (length > 0).then_some(length);
        self
    }

    pub(super) async fn validate(&self, value: &Value) -> laravel::Result<Option<String>> {
        let label = validation_attribute(&self.field.label);
        let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
            return Ok(Some(format!("The {label} field must be a string.")));
        };

        if text.trim().is_empty() {
            return Ok(self.field.required.then(|| format!("The {label} field is required.")));
        }

        if let Some(max) = self.max_length.filter(|max| text.chars().count() > *max) {
            return Ok(Some(format!(
                "The {label} field must not be greater than {max} characters."
            )));
        }

        if self.kind == "email" {
            // Laravel's own `email` rule, so Filament accepts the addresses an app's rules do. The
            // fixed key keeps a name such as `contact.email` from being read as a path.
            let input = Map::from_iter([("value".to_owned(), Value::String(text.to_owned()))]);

            match Rules::new().field("value", [Rule::email()]).validate(&input).await {
                Ok(()) => {}
                Err(ValidationError::Invalid(_)) => {
                    return Ok(Some(format!("The {label} field must be a valid email address.")));
                }
                Err(ValidationError::Failed(error)) => return Err(error),
            }
        }

        Ok(None)
    }

    pub(super) fn props(&self) -> Value {
        json!({
            "type": self.kind,
            "placeholder": self.placeholder,
            "prefix": self.prefix,
            "suffix": self.suffix,
            "maxLength": self.max_length,
        })
    }
}

impl From<TextInput> for Component {
    fn from(input: TextInput) -> Self {
        Component(Inner::Field(Field::TextInput(input)))
    }
}
