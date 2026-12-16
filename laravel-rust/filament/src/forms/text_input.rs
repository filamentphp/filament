use bigdecimal::{BigDecimal, Zero};
use laravel::validation::{Rule, Rules, ValidationError};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::{Affixes, BoxFuture, Field, FieldBase, ResolvedField, RuleShortcut, to_text};
use crate::Context;
use crate::expression::Expression;
use crate::props::{Prop, Props, non_empty};

/// A numeric bound that may be absent. `Kind` is inferred.
pub trait IntoNumericBound<Kind> {
    #[doc(hidden)]
    fn into_numeric_bound(self) -> Prop<Option<f64>>;
}

impl<T: Into<Prop<f64>>> IntoNumericBound<f64> for T {
    fn into_numeric_bound(self) -> Prop<Option<f64>> {
        self.into().optional()
    }
}

impl<F, Fut> IntoNumericBound<Option<f64>> for F
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Option<f64>>> + Send + 'static,
{
    fn into_numeric_bound(self) -> Prop<Option<f64>> {
        self.into()
    }
}

impl IntoNumericBound<Option<f64>> for Option<f64> {
    fn into_numeric_bound(self) -> Prop<Option<f64>> {
        self.into()
    }
}

impl IntoNumericBound<Option<f64>> for Expression<Option<f64>> {
    fn into_numeric_bound(self) -> Prop<Option<f64>> {
        self.into()
    }
}

impl IntoNumericBound<Option<f64>> for Prop<Option<f64>> {
    fn into_numeric_bound(self) -> Prop<Option<f64>> {
        self
    }
}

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

/// A single-line text field.
#[derive(Clone, Debug)]
pub struct TextInput {
    pub(super) field: FieldBase,
    pub(super) input_type: Prop<InputType>,
    pub(super) default: Prop<String>,
    pub(super) placeholder: Prop<String>,
    pub(super) affixes: Affixes,
    pub(super) length: Prop<usize>,
    pub(super) max_length: Prop<usize>,
    pub(super) min_length: Prop<usize>,
    pub(super) input_mode: Prop<String>,
    pub(super) autocomplete: Prop<String>,
    pub(super) autocapitalize: Prop<String>,
    pub(super) read_only: Prop<bool>,
    pub(super) tel_regex: Prop<String>,
    pub(super) trim: Prop<bool>,
    pub(super) datalist: Prop<Vec<String>>,
    pub(super) revealable: Prop<bool>,
    pub(super) copyable: Prop<bool>,
    pub(super) copy_message: Prop<String>,
    pub(super) copy_message_duration: Prop<usize>,
    pub(super) min_value: Prop<Option<f64>>,
    pub(super) max_value: Prop<Option<f64>>,
    pub(super) step: Prop<Option<f64>>,
}

field_builders!(TextInput, own_default);
crate::affix_builders!(TextInput, affixes);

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
            affixes: Affixes::default(),
            length: Prop::fixed(0),
            max_length: Prop::fixed(0),
            min_length: Prop::fixed(0),
            input_mode: Prop::fixed(String::new()),
            autocomplete: Prop::fixed(String::new()),
            autocapitalize: Prop::fixed(String::new()),
            read_only: Prop::fixed(false),
            tel_regex: Prop::fixed(TEL_PATTERN.to_owned()),
            trim: Prop::fixed(false),
            datalist: Prop::fixed(Vec::new()),
            revealable: Prop::fixed(false),
            copyable: Prop::fixed(false),
            copy_message: Prop::fixed(DEFAULT_COPY_MESSAGE.to_owned()),
            copy_message_duration: Prop::fixed(2000),
            min_value: Prop::fixed(None),
            max_value: Prop::fixed(None),
            step: Prop::fixed(None),
        }
    }

    /// Sets what the input holds, as [`InputType`] describes: an `InputType`, a closure that
    /// works it out from the [`Context`] each time the form renders and validates, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows as the user changes the form, such as
    /// an email address or a phone number that another field chooses:
    ///
    /// ```no_run
    /// use filament::expression::{case, state, switch};
    /// use filament::forms::{InputType, TextInput};
    ///
    /// TextInput::new("contact")
    ///     .input_type(switch(
    ///         state("contact_by"),
    ///         InputType::Email,
    ///         [case("phone", InputType::Tel)],
    ///     ));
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

    /// Requires the logged-in user's current password, such as on a form that changes it, with
    /// Laravel's `current_password` rule. Guests fail.
    #[must_use]
    pub fn current_password(mut self) -> Self {
        self.field
            .add_rule_shortcut(RuleShortcut::current_password());
        self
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

    /// Enables copying the displayed input text, excluding affixes. Disabled inputs and
    /// concealed passwords cannot be copied; read-only inputs can.
    #[must_use]
    pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
        self.copyable = copyable.into();
        self
    }

    /// Sets the visible, politely announced success message, `"Copied"` by default: text, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows. An
    /// empty text shows the default.
    #[must_use]
    pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.copy_message = message.into();
        self
    }

    /// Sets how long the success message remains visible in milliseconds, `2000` by default.
    #[must_use]
    pub fn copy_message_duration(mut self, duration: impl Into<Prop<usize>>) -> Self {
        self.copy_message_duration = duration.into();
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

    /// Accepts only numbers, as [`InputType::Numeric`] does. It takes any decimal until
    /// [`step()`](Self::step) sets a step, such as `step(0.01)` for an amount of money.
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
    /// number, a closure returning `f64` or `Option<f64>` (`None` for no minimum), or an
    /// [`Expression`] that the browser follows. Steps count from it.
    #[must_use]
    pub fn min_value<Kind>(mut self, min: impl IntoNumericBound<Kind>) -> Self {
        self.min_value = min.into_numeric_bound();
        self
    }

    /// Sets the highest number a numeric or integer input accepts, as
    /// [`min_value()`](Self::min_value) takes it.
    #[must_use]
    pub fn max_value<Kind>(mut self, max: impl IntoNumericBound<Kind>) -> Self {
        self.max_value = max.into_numeric_bound();
        self
    }

    /// Sets how far a numeric or integer input steps, counted from
    /// [`min_value()`](Self::min_value), or from 0 without one: a number, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. The value must
    /// land on a step. Without one, or when it isn't positive, there's no step: a numeric input
    /// takes any decimal, and an integer input any whole number.
    #[must_use]
    pub fn step(mut self, step: impl Into<Prop<f64>>) -> Self {
        self.step = step.into().optional();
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

    /// Requires exactly this many characters, or digits for a numeric or integer input, setting
    /// [`max_length()`](Self::max_length) and [`min_length()`](Self::min_length) too: a number, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn length(mut self, length: impl Into<Prop<usize>>) -> Self {
        let length = length.into();
        self.max_length = length.clone();
        self.min_length = length.clone();
        self.length = length;
        self
    }

    /// Limits the value to this many characters, or digits for a numeric or integer input,
    /// which it also validates: a number, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn max_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.max_length = length.into();
        self
    }

    /// Requires at least this many characters, or digits for a numeric or integer input, as
    /// [`max_length()`](Self::max_length) takes it.
    #[must_use]
    pub fn min_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.min_length = length.into();
        self
    }

    /// Sets the input's `inputmode` attribute, such as `"decimal"`, which chooses the keyboard
    /// on phones: text, a closure, or an [`Expression`](crate::expression::Expression) that the
    /// browser follows. An empty text leaves the type's own keyboard.
    #[must_use]
    pub fn input_mode(mut self, mode: impl Into<Prop<String>>) -> Self {
        self.input_mode = mode.into();
        self
    }

    /// Sets the input's `autocomplete` attribute, such as `"off"`, `"on"` or `"email"`, as
    /// [`input_mode()`](Self::input_mode) takes it. An empty text leaves it to the browser.
    #[must_use]
    pub fn autocomplete(mut self, autocomplete: impl Into<Prop<String>>) -> Self {
        self.autocomplete = autocomplete.into();
        self
    }

    /// Sets the input's `autocapitalize` attribute, such as `"off"`, `"on"` or `"words"`, as
    /// [`input_mode()`](Self::input_mode) takes it. An empty text leaves it to the browser.
    #[must_use]
    pub fn autocapitalize(mut self, autocapitalize: impl Into<Prop<String>>) -> Self {
        self.autocapitalize = autocapitalize.into();
        self
    }

    /// Lets the user focus and copy the value but not change it: a flag, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. Unlike a disabled
    /// field, it's still submitted and validated as usual.
    #[must_use]
    pub fn read_only(mut self, read_only: impl Into<Prop<bool>>) -> Self {
        self.read_only = read_only.into();
        self
    }

    /// Replaces the pattern a [`tel()`](Self::tel) input's value must match, in the `regex`
    /// crate's syntax, such as `r"^[0-9]+$"`: text, or a closure that works it out from the
    /// [`Context`], not an expression. Only the server checks it. An empty text keeps the
    /// default, which accepts an optional `+`, an optional bracketed area code, then digits,
    /// spaces, `-`, `.` and `/`.
    #[must_use]
    pub fn tel_regex(mut self, regex: impl Into<Prop<String>>) -> Self {
        self.tel_regex = regex.into();
        self
    }

    /// Removes whitespace from the start and end of the text before it's validated and
    /// submitted, so text of only whitespace submits as `null`: a flag, or a closure that works
    /// it out from the [`Context`], not an expression.
    #[must_use]
    pub fn trim(mut self, trim: impl Into<Prop<bool>>) -> Self {
        self.trim = trim.into();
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

    fn supports_local_items(&self) -> bool {
        self.input_type.is_local()
            && self.placeholder.is_local()
            && self.affixes.is_local()
            && self.max_length.is_local()
            && self.min_length.is_local()
            && self.input_mode.is_local()
            && self.autocomplete.is_local()
            && self.autocapitalize.is_local()
            && self.read_only.is_local()
            && self.datalist.is_local()
            && self.revealable.is_local()
            && self.copyable.is_local()
            && self.copy_message.is_local()
            && self.copy_message_duration.is_local()
            && self.min_value.is_local()
            && self.max_value.is_local()
            && self.step.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some() && self.input_type.value().is_some()
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = Vec::new();

        if let Some(error) = self
            .tel_regex
            .value()
            .and_then(|regex| Rule::regex(tel_pattern(regex.clone())).err())
        {
            // A regex parse error spans several lines; its last one names the problem.
            problems.push(format!(
                "its tel_regex() isn't a valid pattern: {}",
                error
                    .to_string()
                    .lines()
                    .last()
                    .unwrap_or_default()
                    .trim_start_matches("error: ")
            ));
        }

        // Only the server trims and checks the pattern, so neither follows an expression.
        for (name, is_expression) in [
            ("tel_regex", self.tel_regex.is_expression()),
            ("trim", self.trim.is_expression()),
        ] {
            if is_expression {
                problems.push(format!(
                    "{name}() takes a fixed value or a closure, not an expression"
                ));
            }
        }

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let props = self.affixes.props(Props::new(), context).await?;

            props
                .prop_map("type", &self.input_type, context, InputType::html)
                .await?
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop_map("maxLength", &self.max_length, context, positive)
                .await?
                .prop_map("minLength", &self.min_length, context, positive)
                .await?
                .prop_map("inputMode", &self.input_mode, context, non_empty)
                .await?
                .prop_map("autocomplete", &self.autocomplete, context, non_empty)
                .await?
                .prop_map("autocapitalize", &self.autocapitalize, context, non_empty)
                .await?
                .prop("readOnly", &self.read_only, context)
                .await?
                .prop("datalist", &self.datalist, context)
                .await?
                .prop("revealable", &self.revealable, context)
                .await?
                .prop("copyable", &self.copyable, context)
                .await?
                .prop_map("copyMessage", &self.copy_message, context, |message| {
                    non_empty(message).unwrap_or_else(|| DEFAULT_COPY_MESSAGE.to_owned())
                })
                .await?
                .prop("copyMessageDuration", &self.copy_message_duration, context)
                .await?
                .prop("minValue", &self.min_value, context)
                .await?
                .prop("maxValue", &self.max_value, context)
                .await?
                .prop_map("step", &self.step, context, positive_step)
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

    /// With [`trim()`](TextInput::trim), text loses whitespace from its start and end. An empty
    /// text submits as `null`, whether or not the app converts empty strings itself. A numeric
    /// input submits its number as decimal text, such as `"19.99"`, and an integer input as a
    /// JSON integer.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let value = match value {
                Value::String(text) if self.trim.resolve(context).await? => {
                    Value::String(text.trim().to_owned())
                }
                value => value,
            };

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

            let text = if self.trim.resolve(context).await? {
                text.trim()
            } else {
                text
            };

            if let Some(error) = self
                .length_error(context, field, Some(text.chars().count()), false)
                .await?
            {
                return Ok(Some(error));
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
                    Rule::regex(tel_pattern(self.tel_regex.resolve(context).await?))
                        .map_err(|error| laravel::Error::msg(error.to_string()))?,
                    "regex",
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
                    .validation_message("min", "The :attribute field must be at least :min.")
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
                        "max",
                        "The :attribute field must not be greater than :max.",
                    )
                    .replace(":max", &max.to_string()),
            ));
        }

        let base = min.unwrap_or(0.0);

        // Without `step()`, a numeric input takes any decimal and an integer input any integer.
        if let Some(step) = positive_step(self.step.resolve(context).await?)
            && !on_step(number, base, step)
        {
            let default = if base == 0.0 {
                "The :attribute field must be a multiple of :value."
            } else {
                "The :attribute field must be :min plus a multiple of :value."
            };

            // `:value` is the step, as in Laravel's `multiple_of` message, so one override words
            // this check and the `multiple_of()` shortcut. `:step` stays for older messages.
            return Ok(Some(
                field
                    .validation_message("multiple_of", default)
                    .replace(":value", &step.to_string())
                    .replace(":step", &step.to_string())
                    .replace(":min", &base.to_string()),
            ));
        }

        // The digits of the number as it's submitted, or `None` with a sign or decimals.
        let text = number.to_string();
        let digits = text
            .bytes()
            .all(|byte| byte.is_ascii_digit())
            .then_some(text.len());

        self.length_error(context, field, digits, true).await
    }

    /// The message for a value of `count` characters, or digits of a number, outside the limits
    /// that [`length()`](Self::length), [`max_length()`](Self::max_length) and
    /// [`min_length()`](Self::min_length) set, or `None`. A number counts as `None` digits when
    /// it has a sign or decimals, which no limit accepts, as in Laravel.
    async fn length_error(
        &self,
        context: &Context,
        field: &ResolvedField,
        count: Option<usize>,
        number: bool,
    ) -> laravel::Result<Option<String>> {
        if let Some(length) = positive(self.length.resolve(context).await?) {
            return Ok((count != Some(length)).then(|| {
                if number {
                    field
                        .validation_message(
                            "digits",
                            "The :attribute field must be :digits digits.",
                        )
                        .replace(":digits", &length.to_string())
                } else {
                    field
                        .validation_message(
                            "size",
                            "The :attribute field must be :size characters.",
                        )
                        .replace(":size", &length.to_string())
                }
            }));
        }

        if let Some(max) = positive(self.max_length.resolve(context).await?)
            && count.is_none_or(|count| count > max)
        {
            let (key, default) = if number {
                (
                    "max_digits",
                    "The :attribute field must not have more than :max digits.",
                )
            } else {
                (
                    "max",
                    "The :attribute field must not be greater than :max characters.",
                )
            };

            return Ok(Some(
                field
                    .validation_message(key, default)
                    .replace(":max", &max.to_string()),
            ));
        }

        if let Some(min) = positive(self.min_length.resolve(context).await?)
            && count.is_none_or(|count| count < min)
        {
            let (key, default) = if number {
                (
                    "min_digits",
                    "The :attribute field must have at least :min digits.",
                )
            } else {
                (
                    "min",
                    "The :attribute field must be at least :min characters.",
                )
            };

            return Ok(Some(
                field
                    .validation_message(key, default)
                    .replace(":min", &min.to_string()),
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

/// `step`, or `None` when it isn't positive.
fn positive_step(step: Option<f64>) -> Option<f64> {
    step.filter(|step| *step > 0.0 && step.is_finite())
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

/// The pattern from [`TextInput::tel_regex`], or [`TEL_PATTERN`] when it's empty.
fn tel_pattern(regex: String) -> String {
    if regex.is_empty() {
        TEL_PATTERN.to_owned()
    } else {
        regex
    }
}

/// The message shown after copying unless [`TextInput::copy_message`] sets another.
const DEFAULT_COPY_MESSAGE: &str = "Copied";

/// `length`, or `None` for `0`, which means no limit.
fn positive(length: usize) -> Option<usize> {
    (length > 0).then_some(length)
}
