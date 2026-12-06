use std::future::Future;

use laravel::validation::{Rule, Rules, ValidationError};
use serde_json::{Map, Value, json};

use super::{BoxFuture, Field, FieldBase, Prop, ResolvedField, non_empty};
use crate::Context;

/// What a [`TextInput`] holds, which sets its HTML input type and how it validates.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
#[non_exhaustive]
pub enum InputType {
    /// Any text.
    #[default]
    Text,
    /// An email address, which validates as one, with the email keyboard on phones.
    Email,
    /// A password, which hides what the user types.
    Password,
    /// A phone number, which validates as one, with the phone keyboard on phones.
    Tel,
    /// An `http` or `https` URL, which validates as one, with the URL keyboard on phones.
    Url,
}

impl InputType {
    /// The HTML input type, which the React component receives as `type`.
    fn html(self) -> &'static str {
        match self {
            Self::Text => "text",
            Self::Email => "email",
            Self::Password => "password",
            Self::Tel => "tel",
            Self::Url => "url",
        }
    }
}

/// A single-line text field.
#[derive(Clone, Debug)]
pub struct TextInput {
    pub(super) field: FieldBase,
    pub(super) input_type: Prop<InputType>,
    pub(super) default: Prop<String>,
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
    pub fn new(name: impl Into<String>) -> Self {
        Self {
            field: FieldBase::new("text-input", name),
            input_type: Prop::fixed(InputType::Text),
            default: Prop::fixed(String::new()),
            placeholder: Prop::fixed(None),
            prefix: Prop::fixed(None),
            suffix: Prop::fixed(None),
            max_length: Prop::fixed(None),
        }
    }

    /// Sets what the input holds, as [`InputType`] describes.
    #[must_use]
    pub fn input_type(mut self, input_type: InputType) -> Self {
        self.input_type = Prop::fixed(input_type);
        self
    }

    /// Works out what the input holds from the [`Context`] each time the form renders and
    /// validates, such as an email address or a phone number that another field chooses.
    #[must_use]
    pub fn input_type_using<F, Fut>(mut self, input_type: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<InputType>> + Send + 'static,
    {
        self.input_type = Prop::using(input_type);
        self
    }

    /// Accepts only email addresses, as [`InputType::Email`] does.
    #[must_use]
    pub fn email(self) -> Self {
        self.input_type(InputType::Email)
    }

    /// Hides what the user types, as [`InputType::Password`] does. Its value still reaches the
    /// browser when the form fills or a hook sets it, so leave passwords out of
    /// [`Form::fill_using`](super::Form::fill_using), and hash them with
    /// [`submitted_state_using()`](Self::submitted_state_using) or in the submit handler.
    #[must_use]
    pub fn password(self) -> Self {
        self.input_type(InputType::Password)
    }

    /// Accepts only phone numbers, as [`InputType::Tel`] does.
    #[must_use]
    pub fn tel(self) -> Self {
        self.input_type(InputType::Tel)
    }

    /// Accepts only `http` and `https` URLs, as [`InputType::Url`] does.
    #[must_use]
    pub fn url(self) -> Self {
        self.input_type(InputType::Url)
    }

    /// Sets the value the input starts with when the form has none.
    #[must_use]
    pub fn default(mut self, value: impl Into<String>) -> Self {
        self.default = Prop::fixed(value.into());
        self
    }

    /// Works out the value the input starts with when the form has none from the [`Context`],
    /// such as from the user's settings.
    #[must_use]
    pub fn default_using<F, Fut>(mut self, value: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.default = Prop::using(value);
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

impl Field for TextInput {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(json!({
                "type": self.input_type.resolve(context).await?.html(),
                "placeholder": self.placeholder.resolve(context).await?,
                "prefix": self.prefix.resolve(context).await?,
                "suffix": self.suffix.resolve(context).await?,
                "maxLength": self.max_length.resolve(context).await?,
            }))
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::String(self.default.resolve(context).await?)) })
    }

    /// A filled number becomes the text the input holds.
    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Number(number) => Value::String(number.to_string()),
                value => value,
            })
        })
    }

    /// An empty text submits as `null`, whether or not the app converts empty strings itself.
    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::String(text) if text.is_empty() => Value::Null,
                value => value,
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
            let label = field.validation_label();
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

            // Laravel's own rules, so Filament accepts the values an app's rules do.
            let (rule, message) = match self.input_type.resolve(context).await? {
                InputType::Email => (Rule::email(), "must be a valid email address"),
                InputType::Url => (Rule::url(["http", "https"]), "must be a valid URL"),
                InputType::Tel => (
                    Rule::regex(TEL_PATTERN).map_err(|error| laravel::Error::msg(error.to_string()))?,
                    "must be a valid phone number",
                ),
                _ => return Ok(None),
            };
            // The fixed key keeps a name such as `contact.email` from being read as a path.
            let input = Map::from_iter([("value".to_owned(), Value::String(text.to_owned()))]);

            match Rules::new().field("value", [rule]).validate(&input).await {
                Ok(()) => Ok(None),
                Err(ValidationError::Invalid(_)) => Ok(Some(format!("The {label} field {message}."))),
                Err(ValidationError::Failed(error)) => Err(error),
            }
        })
    }
}

/// A phone number: an optional `+`, an optional bracketed area code, then digits, spaces, `-`,
/// `.` and `/`.
const TEL_PATTERN: &str = r"^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$";

/// `length`, or `None` for `0`, which means no limit.
fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}
