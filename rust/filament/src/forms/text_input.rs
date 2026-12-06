use std::future::Future;

use laravel::validation::{Rule, Rules, ValidationError};
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FieldBase, Prop, ResolvedField, non_empty};
use crate::Context;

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
            field: FieldBase::new("text-input", name),
            email: Prop::fixed(false),
            password: false,
            default: None,
            placeholder: Prop::fixed(None),
            prefix: Prop::fixed(None),
            suffix: Prop::fixed(None),
            max_length: Prop::fixed(None),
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
        self.email = Prop::fixed(true);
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
        self.placeholder = Prop::fixed(non_empty(placeholder.into()));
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
        self.prefix = Prop::fixed(non_empty(prefix.into()));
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
        self.suffix = Prop::fixed(non_empty(suffix.into()));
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
        self.max_length = Prop::fixed(positive(length));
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
}

/// `length`, or `None` for `0`, which means no limit.
fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}

impl Field for TextInput {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let email = self.email.resolve(context).await?;

            Ok(json!({
                "type": if self.password { "password" } else if email { "email" } else { "text" },
                "placeholder": self.placeholder.resolve(context).await?,
                "prefix": self.prefix.resolve(context).await?,
                "suffix": self.suffix.resolve(context).await?,
                "maxLength": self.max_length.resolve(context).await?,
            }))
        })
    }

    fn default_state(&self) -> Value {
        Value::String(self.default.clone().unwrap_or_default())
    }

    /// A filled number becomes the text the input holds.
    fn hydrate_state(&self, value: Value) -> Value {
        match value {
            Value::Number(number) => Value::String(number.to_string()),
            value => value,
        }
    }

    /// An empty text submits as `null`, as in Filament PHP, whether or not the app converts
    /// empty strings itself.
    fn dehydrate_state(&self, value: Value) -> Value {
        match value {
            Value::String(text) if text.is_empty() => Value::Null,
            value => value,
        }
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let label = field.attribute();
            let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
                return Ok(Some(format!("The {label} field must be a string.")));
            };

            if text.trim().is_empty() {
                return Ok(field.required_error(&Value::Null));
            }

            if let Some(max) = self
                .max_length
                .resolve(context)
                .await?
                .filter(|max| text.chars().count() > *max)
            {
                return Ok(Some(format!(
                    "The {label} field must not be greater than {max} characters."
                )));
            }

            if self.email.resolve(context).await? {
                // Laravel's own `email` rule, so Filament accepts the addresses an app's rules
                // do. The fixed key keeps a name such as `contact.email` from being read as a
                // path.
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
        })
    }
}
