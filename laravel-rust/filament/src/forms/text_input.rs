use laravel::validation::{Rule, Rules, ValidationError};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::{BoxFuture, Field, FieldBase, ResolvedField, non_empty, to_text};
use crate::Context;
use crate::props::{Prop, Props};

/// What a [`TextInput`] holds, which sets its HTML input type and how it validates.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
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

impl From<InputType> for Prop<InputType> {
    fn from(input_type: InputType) -> Self {
        Self::fixed(input_type)
    }
}

/// A single-line text field.
#[derive(Clone, Debug)]
pub struct TextInput {
    pub(super) field: FieldBase,
    pub(super) input_type: Prop<InputType>,
    pub(super) default: Prop<String>,
    pub(super) placeholder: Prop<String>,
    pub(super) prefix: Prop<String>,
    pub(super) suffix: Prop<String>,
    pub(super) max_length: Prop<usize>,
    pub(super) datalist: Prop<Vec<String>>,
    pub(super) revealable: Prop<bool>,
}

field_builders!(TextInput);

impl TextInput {
    /// Creates a text input for the form value `name`. Until [`TextInput::label`] sets one, its
    /// label comes from the name, so `support_email` is labelled "Support email".
    #[must_use]
    pub fn new(name: impl Into<super::FieldName>) -> Self {
        Self {
            field: FieldBase::new("text-input", name),
            input_type: Prop::fixed(InputType::Text),
            default: Prop::fixed(String::new()),
            placeholder: Prop::fixed(String::new()),
            prefix: Prop::fixed(String::new()),
            suffix: Prop::fixed(String::new()),
            max_length: Prop::fixed(0),
            datalist: Prop::fixed(Vec::new()),
            revealable: Prop::fixed(false),
        }
    }

    /// Sets what the input holds, as [`InputType`] describes: an `InputType`, a closure that
    /// works it out from the [`Context`] each time the form renders and validates, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form, such as
    /// an email address or a phone number that another field chooses:
    ///
    /// ```no_run
    /// # use filament::expression::{case, state, switch};
    /// # use filament::forms::{InputType, TextInput};
    /// TextInput::new("contact").input_type(switch(state("contact_by"), InputType::Email, [case("phone", InputType::Tel)]));
    /// ```
    #[must_use]
    pub fn input_type(mut self, input_type: impl Into<Prop<InputType>>) -> Self {
        self.input_type = input_type.into();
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
    /// [`submit_using()`](Self::submit_using) or in the submit handler.
    #[must_use]
    pub fn password(self) -> Self {
        self.input_type(InputType::Password)
    }

    /// Shows a button that reveals and hides what the user types while the input is an
    /// [`InputType::Password`], which a disabled field disables: a flag, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Revealing changes only what the
    /// screen shows, so the value is as exposed as with [`TextInput::password`] alone.
    #[must_use]
    pub fn revealable(mut self, revealable: impl Into<Prop<bool>>) -> Self {
        self.revealable = revealable.into();
        self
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

    /// Sets the value the input starts with when the form has none: text, or a closure that
    /// works it out from the [`Context`], such as from the user's settings.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<String>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets the text shown in the empty input: text, a closure that works it out from the
    /// [`Context`] each time the form renders, or an [`Expression`](crate::expression::Expression) that the browser
    /// follows. An empty text shows none.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Shows text before the input, such as `https://`, as [`TextInput::placeholder`] takes it.
    #[must_use]
    pub fn prefix(mut self, prefix: impl Into<Prop<String>>) -> Self {
        self.prefix = prefix.into();
        self
    }

    /// Shows text after the input, such as a unit, as [`TextInput::placeholder`] takes it.
    #[must_use]
    pub fn suffix(mut self, suffix: impl Into<Prop<String>>) -> Self {
        self.suffix = suffix.into();
        self
    }

    /// Limits the value to this many characters, which it also validates: a number, a closure,
    /// or an [`Expression`](crate::expression::Expression) that the browser follows. `0` means no limit.
    #[must_use]
    pub fn max_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.max_length = length.into();
        self
    }

    /// Suggests values as the user types, such as `["BMW", "Ford", "Toyota"]`: a list, a
    /// closure that works it out from the [`Context`] each time the form renders, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. The user can still type any other
    /// value, and the suggestions aren't validated; use a [`Select`](super::Select) to limit the
    /// value to a list.
    #[must_use]
    pub fn datalist(mut self, values: impl Into<Prop<Vec<String>>>) -> Self {
        self.datalist = values.into();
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

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            Props::new()
                .prop_map("type", &self.input_type, context, InputType::html)
                .await?
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop_map("prefix", &self.prefix, context, non_empty)
                .await?
                .prop_map("suffix", &self.suffix, context, non_empty)
                .await?
                .prop_map("maxLength", &self.max_length, context, positive)
                .await?
                .prop("datalist", &self.datalist, context)
                .await?
                .prop("revealable", &self.revealable, context)
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::String(self.default.resolve(context).await?)) })
    }

    /// A filled number or boolean becomes the text the input holds, such as `1000` for a
    /// whole float and `"true"` for `true`.
    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(to_text(value)) })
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
            let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
                return Ok(Some(
                    field.validation_message("string", "The :attribute field must be a string."),
                ));
            };

            if text.trim().is_empty() {
                return Ok(field.required_error(&Value::Null));
            }

            if let Some(max) = self
                .max_length
                .resolve(context)
                .await
                .map(positive)?
                .filter(|max| text.chars().count() > *max)
            {
                return Ok(Some(
                    field
                        .validation_message(
                            "max_length",
                            "The :attribute field must not be greater than :max characters.",
                        )
                        .replace(":max", &max.to_string()),
                ));
            }

            // Laravel's own rules, so Filament accepts the values an app's rules do.
            let (rule, key, message) = match self.input_type.resolve(context).await? {
                InputType::Email => (
                    Rule::email(),
                    "email",
                    "The :attribute field must be a valid email address.",
                ),
                InputType::Url => (
                    Rule::url(["http", "https"]),
                    "url",
                    "The :attribute field must be a valid URL.",
                ),
                InputType::Tel => (
                    Rule::regex(TEL_PATTERN).map_err(|error| laravel::Error::msg(error.to_string()))?,
                    "tel",
                    "The :attribute field must be a valid phone number.",
                ),
                _ => return Ok(None),
            };
            // The fixed key keeps a name such as `contact.email` from being read as a path.
            let input = Map::from_iter([("value".to_owned(), Value::String(text.to_owned()))]);

            match Rules::new().field("value", [rule]).validate(&input).await {
                Ok(()) => Ok(None),
                Err(ValidationError::Invalid(_)) => Ok(Some(field.validation_message(key, message))),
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
