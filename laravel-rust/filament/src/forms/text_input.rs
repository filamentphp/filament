use bigdecimal::{BigDecimal, Zero};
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
    /// A search term: any text, as [`InputType::Text`] holds, which browsers may show with a
    /// button that clears it and phones with a search key.
    Search,
    /// A phone number, which validates as one, with the phone keyboard on phones.
    Tel,
    /// An `http` or `https` URL, which validates as one, with the URL keyboard on phones.
    Url,
    /// A number, which the browser steps through and the submit handler receives as decimal
    /// text, such as `"19.99"`, so it never rounds through a float.
    Numeric,
    /// A whole number, which the browser steps through and the submit handler receives as a
    /// JSON integer.
    Integer,
}

impl InputType {
    /// The HTML input type, which the React component receives as `type`.
    fn html(self) -> &'static str {
        match self {
            Self::Text => "text",
            Self::Email => "email",
            Self::Password => "password",
            Self::Search => "search",
            Self::Tel => "tel",
            Self::Url => "url",
            Self::Numeric => "numeric",
            Self::Integer => "integer",
        }
    }

    /// Whether the input holds a number rather than text.
    fn is_number(self) -> bool {
        matches!(self, Self::Numeric | Self::Integer)
    }
}

impl From<InputType> for Prop<InputType> {
    fn from(input_type: InputType) -> Self {
        Self::fixed(input_type)
    }
}

/// How a phone's keyboard capitalizes what the user types in a [`TextInput`], as the HTML
/// `autocapitalize` attribute says. It changes only the keyboard: the user can still type any
/// case, and the value isn't converted.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Autocapitalize {
    /// No letter, such as for usernames and codes.
    None,
    /// The first letter of each sentence.
    Sentences,
    /// The first letter of each word, such as for names.
    Words,
    /// Every letter, such as for references and postcodes.
    Characters,
}

/// Which keyboard a phone shows for a [`TextInput`], as the HTML `inputmode` attribute says.
/// It changes only the keyboard, never what the input accepts, so pair
/// [`InputMode::Numeric`] with validation when the value must be a number.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum InputMode {
    /// No keyboard, for an input with its own way to enter values.
    None,
    /// The usual keyboard for the user's language.
    Text,
    /// Digits and a decimal separator.
    Decimal,
    /// Digits only, such as for a PIN or a one-time code.
    Numeric,
    /// A phone keypad.
    Tel,
    /// A keyboard with a search key.
    Search,
    /// A keyboard with `@` and `.`.
    Email,
    /// A keyboard with `/` and `.`.
    Url,
}

impl From<Autocapitalize> for Prop<Option<Autocapitalize>> {
    fn from(autocapitalize: Autocapitalize) -> Self {
        Self::fixed(Some(autocapitalize))
    }
}

impl From<Option<Autocapitalize>> for Prop<Option<Autocapitalize>> {
    fn from(autocapitalize: Option<Autocapitalize>) -> Self {
        Self::fixed(autocapitalize)
    }
}

impl From<InputMode> for Prop<Option<InputMode>> {
    fn from(input_mode: InputMode) -> Self {
        Self::fixed(Some(input_mode))
    }
}

impl From<Option<InputMode>> for Prop<Option<InputMode>> {
    fn from(input_mode: Option<InputMode>) -> Self {
        Self::fixed(input_mode)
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
    pub(super) read_only: Prop<bool>,
    pub(super) autocomplete: Prop<String>,
    pub(super) autocapitalize: Prop<Option<Autocapitalize>>,
    pub(super) input_mode: Prop<Option<InputMode>>,
    pub(super) datalist: Prop<Vec<String>>,
    pub(super) revealable: Prop<bool>,
    pub(super) min_value: Prop<Option<f64>>,
    pub(super) max_value: Prop<Option<f64>>,
    pub(super) step: Prop<f64>,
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
            read_only: Prop::fixed(false),
            autocomplete: Prop::fixed(String::new()),
            autocapitalize: Prop::fixed(None),
            input_mode: Prop::fixed(None),
            datalist: Prop::fixed(Vec::new()),
            revealable: Prop::fixed(false),
            min_value: Prop::fixed(None),
            max_value: Prop::fixed(None),
            step: Prop::fixed(1.0),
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

    /// Accepts only numbers, as [`InputType::Numeric`] does. The browser steps by
    /// [`step()`](Self::step), which is `1` until you set it, so set it for decimals, such as
    /// `step(0.01)` for an amount of money.
    #[must_use]
    pub fn numeric(self) -> Self {
        self.input_type(InputType::Numeric)
    }

    /// Accepts only whole numbers, as [`InputType::Integer`] does.
    #[must_use]
    pub fn integer(self) -> Self {
        self.input_type(InputType::Integer)
    }

    /// Sets the lowest number a numeric or integer input accepts, which it also validates: a
    /// number, a closure that returns `Some` number or `None` for no minimum, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Steps count from it.
    #[must_use]
    pub fn min_value(mut self, min: impl Into<Prop<Option<f64>>>) -> Self {
        self.min_value = min.into();
        self
    }

    /// Sets the highest number a numeric or integer input accepts, as
    /// [`min_value()`](Self::min_value) takes it.
    #[must_use]
    pub fn max_value(mut self, max: impl Into<Prop<Option<f64>>>) -> Self {
        self.max_value = max.into();
        self
    }

    /// Sets how far a numeric or integer input steps, `1` by default, counted from
    /// [`min_value()`](Self::min_value), or from 0 without one: a number, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. The value must land on a step, and
    /// a step that isn't positive counts as `1`.
    #[must_use]
    pub fn step(mut self, step: impl Into<Prop<f64>>) -> Self {
        self.step = step.into();
        self
    }

    /// Sets the value the input starts with when the form has none: text, or a closure that
    /// works it out from the [`Context`], such as from the user's settings. A numeric or integer
    /// input reads it as a number, such as `"1"`.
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

    /// Sets whether the user can focus and select the value but not change it: a flag, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    ///
    /// Unlike [`disabled()`](Self::disabled), a read-only input still validates and submits the
    /// value the browser sends, which the user can change outside the page. It isn't
    /// authorization: use `disabled()` with a closure that checks the request when the value
    /// must stay as the server holds it.
    #[must_use]
    pub fn read_only(mut self, read_only: impl Into<Prop<bool>>) -> Self {
        self.read_only = read_only.into();
        self
    }

    /// Tells browsers and password managers what to fill in, with the HTML `autocomplete` token,
    /// such as `"email"`, `"one-time-code"` or `"new-password"`, or `"off"` to ask them not to
    /// suggest values, as [`TextInput::placeholder`] takes it. An empty text leaves it to the
    /// browser. Password managers may ignore `"off"`.
    #[must_use]
    pub fn autocomplete(mut self, autocomplete: impl Into<Prop<String>>) -> Self {
        self.autocomplete = autocomplete.into();
        self
    }

    /// Sets how a phone's keyboard capitalizes what the user types, as [`Autocapitalize`]
    /// describes: an `Autocapitalize`, `None` to leave it to the browser, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn autocapitalize(
        mut self,
        autocapitalize: impl Into<Prop<Option<Autocapitalize>>>,
    ) -> Self {
        self.autocapitalize = autocapitalize.into();
        self
    }

    /// Sets which keyboard a phone shows, as [`InputMode`] describes: an `InputMode`, `None` to
    /// leave it to the [input type](Self::input_type), a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It doesn't change
    /// what the input accepts.
    #[must_use]
    pub fn input_mode(mut self, input_mode: impl Into<Prop<Option<InputMode>>>) -> Self {
        self.input_mode = input_mode.into();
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
                .prop("readOnly", &self.read_only, context)
                .await?
                .prop_map("autocomplete", &self.autocomplete, context, non_empty)
                .await?
                .prop("autocapitalize", &self.autocapitalize, context)
                .await?
                .prop("inputMode", &self.input_mode, context)
                .await?
                .prop("datalist", &self.datalist, context)
                .await?
                .prop("revealable", &self.revealable, context)
                .await?
                .prop("minValue", &self.min_value, context)
                .await?
                .prop("maxValue", &self.max_value, context)
                .await?
                .prop_map("step", &self.step, context, step_or_one)
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let default = Value::String(self.default.resolve(context).await?);

            if self.input_type.resolve(context).await?.is_number() {
                return Ok(to_number(default));
            }

            Ok(default)
        })
    }

    /// A filled number or boolean becomes the text the input holds, such as `1000` for a
    /// whole float and `"true"` for `true`. A numeric or integer input holds a number instead,
    /// so filled text such as `"19.99"` becomes one.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if self.input_type.resolve(context).await?.is_number() {
                return Ok(to_number(value));
            }

            Ok(to_text(value))
        })
    }

    /// An empty text submits as `null`, whether or not the app converts empty strings itself.
    /// A numeric input submits its number as decimal text, such as `"19.99"`, and an integer
    /// input as a JSON integer.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match (self.input_type.resolve(context).await?, value) {
                (InputType::Numeric, Value::Number(number)) => number
                    .as_f64()
                    .map_or(Value::Null, |number| Value::String(number.to_string())),
                #[expect(
                    clippy::cast_possible_truncation,
                    reason = "validation rejects integers beyond ±(2⁵³ − 1)"
                )]
                (InputType::Integer, Value::Number(number)) => number
                    .as_f64()
                    .map_or(Value::Null, |number| Value::from(number as i64)),
                (_, Value::String(text)) if text.is_empty() => Value::Null,
                (_, value) => value,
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
            let input_type = self.input_type.resolve(context).await?;

            if input_type.is_number() {
                return self
                    .validate_number(context, value, field, input_type)
                    .await;
            }

            let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
                return Ok(Some(field.validation_message(
                    "string",
                    "The :attribute field must be a string.",
                )));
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
            let (rule, key, message) = match input_type {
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
                    Rule::regex(TEL_PATTERN)
                        .map_err(|error| laravel::Error::msg(error.to_string()))?,
                    "tel",
                    "The :attribute field must be a valid phone number.",
                ),
                _ => return Ok(None),
            };
            // The fixed key keeps a name such as `contact.email` from being read as a path.
            let input = Map::from_iter([("value".to_owned(), Value::String(text.to_owned()))]);

            match Rules::new().field("value", [rule]).validate(&input).await {
                Ok(()) => Ok(None),
                Err(ValidationError::Invalid(_)) => {
                    Ok(Some(field.validation_message(key, message)))
                }
                Err(ValidationError::Failed(error)) => Err(error),
            }
        })
    }
}

impl TextInput {
    /// The validation message for the value of a numeric or integer input, or `None`.
    async fn validate_number(
        &self,
        context: &Context,
        value: &Value,
        field: &ResolvedField,
        input_type: InputType,
    ) -> laravel::Result<Option<String>> {
        let not_a_number =
            || field.validation_message("numeric", "The :attribute field must be a number.");

        let number = match value {
            Value::Null => return Ok(field.required_error(&Value::Null)),
            Value::Number(number) => number.as_f64().unwrap_or(f64::NAN),
            _ => return Ok(Some(not_a_number())),
        };

        if !number.is_finite() {
            return Ok(Some(not_a_number()));
        }

        if input_type == InputType::Integer {
            if number.fract() != 0.0 {
                return Ok(Some(field.validation_message(
                    "integer",
                    "The :attribute field must be an integer.",
                )));
            }

            if number.abs() > MAX_SAFE_INTEGER {
                return Ok(Some(
                    field
                        .validation_message(
                            "between",
                            "The :attribute field must be between :min and :max.",
                        )
                        .replace(":min", &format!("-{MAX_SAFE_INTEGER}"))
                        .replace(":max", &MAX_SAFE_INTEGER.to_string()),
                ));
            }
        } else if significant_digits(number) > MAX_SIGNIFICANT_DIGITS {
            return Ok(Some(
                field
                    .validation_message(
                        "significant_digits",
                        "The :attribute field must not have more than :max significant digits.",
                    )
                    .replace(":max", &MAX_SIGNIFICANT_DIGITS.to_string()),
            ));
        }

        let min = self.min_value.resolve(context).await?;

        if let Some(min) = min.filter(|min| number < *min) {
            return Ok(Some(
                field
                    .validation_message("min_value", "The :attribute field must be at least :min.")
                    .replace(":min", &min.to_string()),
            ));
        }

        if let Some(max) = self
            .max_value
            .resolve(context)
            .await?
            .filter(|max| number > *max)
        {
            return Ok(Some(
                field
                    .validation_message(
                        "max_value",
                        "The :attribute field must not be greater than :max.",
                    )
                    .replace(":max", &max.to_string()),
            ));
        }

        let step = step_or_one(self.step.resolve(context).await?);
        let base = min.unwrap_or(0.0);

        if !on_step(number, base, step) {
            let default = if base == 0.0 {
                "The :attribute field must be a multiple of :step."
            } else {
                "The :attribute field must be :min plus a multiple of :step."
            };

            return Ok(Some(
                field
                    .validation_message("step", default)
                    .replace(":step", &step.to_string())
                    .replace(":min", &base.to_string()),
            ));
        }

        Ok(None)
    }
}

/// The largest integer the browser holds exactly, 2⁵³ − 1.
const MAX_SAFE_INTEGER: f64 = 9_007_199_254_740_991.0;

/// The most significant digits a numeric input's value may have, which the browser holds exactly.
const MAX_SIGNIFICANT_DIGITS: usize = 15;

/// How many significant digits `number` has, written as the shortest text that reads back as
/// it, as the browser writes it too.
fn significant_digits(number: f64) -> usize {
    let text = number.abs().to_string();
    let digits = text.replace('.', "");

    digits
        .trim_start_matches('0')
        .trim_end_matches('0')
        .len()
        .max(1)
}

/// Compare decimal values, so the tolerance cannot grow to accept off-step numbers.
fn on_step(number: f64, base: f64, step: f64) -> bool {
    let (Ok(number), Ok(base), Ok(step)) = (
        number.to_string().parse::<BigDecimal>(),
        base.to_string().parse::<BigDecimal>(),
        step.to_string().parse::<BigDecimal>(),
    ) else {
        return false;
    };

    ((number - base) % step).is_zero()
}

/// `step`, or `1` when it isn't positive.
fn step_or_one(step: f64) -> f64 {
    if step > 0.0 && step.is_finite() {
        step
    } else {
        1.0
    }
}

/// A filled value as the number a numeric or integer input holds: a number stays one, decimal
/// text such as `"-19.99"` becomes one, and empty text becomes `null`. Anything else is
/// unchanged, so it fails validation.
fn to_number(value: Value) -> Value {
    match value {
        Value::String(text) if text.trim().is_empty() => Value::Null,
        Value::String(text) if is_decimal(text.trim()) => match text.trim().parse::<i64>() {
            Ok(whole) => Value::from(whole),
            Err(_) => text
                .trim()
                .parse::<f64>()
                .ok()
                .and_then(serde_json::Number::from_f64)
                .map_or(Value::String(text), Value::Number),
        },
        value => value,
    }
}

/// Whether `text` is a plain decimal number: an optional `-`, digits, and optionally `.` and
/// more digits.
fn is_decimal(text: &str) -> bool {
    let digits = text.strip_prefix('-').unwrap_or(text);
    let (whole, fraction) = digits.split_once('.').unwrap_or((digits, "0"));

    [whole, fraction]
        .iter()
        .all(|part| !part.is_empty() && part.bytes().all(|byte| byte.is_ascii_digit()))
}

/// A phone number: an optional `+`, an optional bracketed area code, then digits, spaces, `-`,
/// `.` and `/`.
const TEL_PATTERN: &str = r"^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$";

/// `length`, or `None` for `0`, which means no limit.
fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}
