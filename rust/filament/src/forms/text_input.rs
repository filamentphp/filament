use std::future::Future;

use laravel::validation::{Rule, Rules, ValidationError};
use serde_json::{Map, Value, json};

use super::{Field, FieldBase, FormState, Prop, Resolved, non_empty, validation_attribute};
use crate::Context;
use crate::schema::{Component, Inner};

/// A single-line text field.
#[derive(Clone, Debug)]
pub struct TextInput {
    pub(super) field: FieldBase,
    pub(super) email: Prop<bool>,
    pub(super) password: bool,
    pub(super) default: Option<String>,
    pub(super) placeholder: Prop<Option<String>>,
    pub(super) prefix: Prop<Option<String>>,
    pub(super) suffix: Prop<Option<String>>,
    pub(super) max_length: Prop<Option<usize>>,
}

field_builders!(TextInput);

impl TextInput {
    /// Creates a text input for the form value `name`. Until [`TextInput::label`] sets one, its
    /// label comes from the name, so `support_email` is labelled "Support email".
    #[must_use]
    pub fn make(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new(name.into()),
            email: Prop::Value(false),
            password: false,
            default: None,
            placeholder: Prop::Value(None),
            prefix: Prop::Value(None),
            suffix: Prop::Value(None),
            max_length: Prop::Value(None),
        }
    }

    /// Hides what the user types, for a password. Its value still reaches the browser when the
    /// form fills or a hook sets it, so leave passwords out of [`Form::fill_using`](super::Form::fill_using),
    /// and hash them with [`dehydrate_state_using()`](Self::dehydrate_state_using) or in the
    /// submit handler.
    #[must_use]
    pub fn password(mut self) -> Self {
        self.password = true;
        self
    }

    /// Accepts only email addresses, and shows the email keyboard on phones.
    #[must_use]
    pub fn email(mut self) -> Self {
        self.email = Prop::Value(true);
        self
    }

    /// Accepts only email addresses when `email` returns `true`, from the [`Context`] each time
    /// the form renders and validates, such as when another field chooses how to contact someone.
    #[must_use]
    pub fn email_using<F, Fut>(mut self, email: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
    {
        self.email = Prop::using(email);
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
        self.placeholder = Prop::Value(non_empty(placeholder.into()));
        self
    }

    /// Works out the text shown in the empty input from the [`Context`] each time the form
    /// renders. An empty text shows none.
    #[must_use]
    pub fn placeholder_using<F, Fut>(mut self, placeholder: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.placeholder = Prop::using_map(placeholder, non_empty);
        self
    }

    /// Shows text before the input, such as `https://`.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<String>) -> Self {
        self.prefix = Prop::Value(non_empty(prefix.into()));
        self
    }

    /// Works out the text shown before the input from the [`Context`] each time the form
    /// renders. An empty text shows none.
    #[must_use]
    pub fn prefix_using<F, Fut>(mut self, prefix: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.prefix = Prop::using_map(prefix, non_empty);
        self
    }

    /// Shows text after the input, such as a unit.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<String>) -> Self {
        self.suffix = Prop::Value(non_empty(suffix.into()));
        self
    }

    /// Works out the text shown after the input from the [`Context`] each time the form
    /// renders, such as a unit that another field chooses. An empty text shows none.
    #[must_use]
    pub fn suffix_using<F, Fut>(mut self, suffix: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.suffix = Prop::using_map(suffix, non_empty);
        self
    }

    /// Limits the value to this many characters. `0` means no limit.
    #[must_use]
    pub fn max_length(mut self, length: usize) -> Self {
        self.max_length = Prop::Value(positive(length));
        self
    }

    /// Works out the limit on the value's characters from the [`Context`] each time the form
    /// renders and validates. `0` means no limit.
    #[must_use]
    pub fn max_length_using<F, Fut>(mut self, length: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<usize>> + Send + 'static,
    {
        self.max_length = Prop::using_map(length, positive);
        self
    }

    pub(super) async fn validate(
        &self,
        context: &Context,
        value: &Value,
        state: &FormState,
        resolved: &Resolved,
    ) -> laravel::Result<Option<String>> {
        let label = validation_attribute(&resolved.label);
        let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
            return Ok(Some(format!("The {label} field must be a string.")));
        };

        if text.trim().is_empty() {
            return Ok(resolved.required.then(|| format!("The {label} field is required.")));
        }

        if let Some(max) = self
            .max_length
            .resolve(context, state)
            .await?
            .filter(|max| text.chars().count() > *max)
        {
            return Ok(Some(format!(
                "The {label} field must not be greater than {max} characters."
            )));
        }

        if self.email.resolve(context, state).await? {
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

    pub(super) async fn props(&self, context: &Context, state: &FormState) -> laravel::Result<Value> {
        let email = self.email.resolve(context, state).await?;

        Ok(json!({
            "type": if self.password { "password" } else if email { "email" } else { "text" },
            "placeholder": self.placeholder.resolve(context, state).await?,
            "prefix": self.prefix.resolve(context, state).await?,
            "suffix": self.suffix.resolve(context, state).await?,
            "maxLength": self.max_length.resolve(context, state).await?,
        }))
    }
}

/// `length`, or `None` for `0`, which means no limit.
fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}

impl From<TextInput> for Component {
    fn from(input: TextInput) -> Self {
        Component(std::sync::Arc::new(Inner::Field(Field::TextInput(input))))
    }
}
