use serde_json::Value;

use super::text_lengths::{TextLengths, positive};
use super::{BoxFuture, Field, FieldBase, FieldName, ResolvedField, to_text};
use crate::props::{Prop, Props, non_empty};
use crate::{Attributes, Context};

/// A multiline text field.
#[derive(Clone, Debug)]
pub struct Textarea {
    field: FieldBase,
    default: Prop<String>,
    placeholder: Prop<String>,
    lengths: TextLengths,
    autocomplete: Prop<String>,
    read_only: Prop<bool>,
    rows: Prop<usize>,
    cols: Prop<usize>,
    autosize: Prop<bool>,
    grammarly_disabled: Prop<bool>,
}

crate::field_builders!(Textarea, own_default);

impl Textarea {
    /// Creates a textarea for the form value `name`.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("textarea", name),
            default: Prop::fixed(String::new()),
            placeholder: Prop::fixed(String::new()),
            lengths: TextLengths::default(),
            autocomplete: Prop::fixed(String::new()),
            read_only: Prop::fixed(false),
            rows: Prop::fixed(0),
            cols: Prop::fixed(0),
            autosize: Prop::fixed(false),
            grammarly_disabled: Prop::fixed(false),
        }
    }

    /// Creates a textarea for the form value that `case` describes, with the attribute's label
    /// and rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a textarea for a value stored on the link to the owner of a related record action,
    /// as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state path is
    /// `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }

    /// Sets the text the field starts with when the form has none.
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<String>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets the text shown while the textarea is empty.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Sets the initial number of lines, or the minimum when autosizing.
    #[must_use]
    pub fn rows(mut self, rows: impl Into<Prop<usize>>) -> Self {
        self.rows = rows.into();
        self
    }

    /// Sets the HTML `cols` attribute. The textarea fills its container.
    #[must_use]
    pub fn cols(mut self, cols: impl Into<Prop<usize>>) -> Self {
        self.cols = cols.into();
        self
    }

    /// Grows and shrinks the textarea with its content instead of allowing manual resizing.
    #[must_use]
    pub fn autosize(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.autosize = condition.into();
        self
    }

    /// Asks Grammarly to leave the field alone.
    #[must_use]
    pub fn disable_grammarly(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grammarly_disabled = condition.into();
        self
    }

    /// Sets the browser's `autocomplete` attribute, such as `"street-address"` or `"off"`.
    #[must_use]
    pub fn autocomplete(mut self, autocomplete: impl Into<Prop<String>>) -> Self {
        self.autocomplete = autocomplete.into();
        self
    }

    /// Allows focus and copying but prevents editing. The value still validates and submits.
    #[must_use]
    pub fn read_only(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.read_only = condition.into();
        self
    }

    /// Requires exactly this many characters, setting both length limits.
    #[must_use]
    pub fn length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths = TextLengths::exact(length.into());
        self
    }

    /// Requires at least this many characters.
    #[must_use]
    pub fn min_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths.min = length.into();
        self
    }

    /// Limits the text to this many characters.
    #[must_use]
    pub fn max_length(mut self, length: impl Into<Prop<usize>>) -> Self {
        self.lengths.max = length.into();
        self
    }
}

impl Field for Textarea {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn shows_conflict_values<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(true) })
    }

    #[cfg(feature = "agents")]
    fn agent_draft<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Option<bool>> {
        Box::pin(async move { Ok((!self.read_only.resolve(context).await?).then_some(true)) })
    }

    fn supports_local_items(&self) -> bool {
        self.placeholder.is_local()
            && self.lengths.min.is_local()
            && self.lengths.max.is_local()
            && self.autocomplete.is_local()
            && self.read_only.is_local()
            && self.rows.is_local()
            && self.cols.is_local()
            && self.autosize.is_local()
            && self.grammarly_disabled.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut props = Props::new();
            if self.field.has_state_cleanup() {
                props = props.insert("hasStateCleanup", true);
            }

            props
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop_map("maxLength", &self.lengths.max, context, positive)
                .await?
                .prop_map("minLength", &self.lengths.min, context, positive)
                .await?
                .prop_map("autocomplete", &self.autocomplete, context, non_empty)
                .await?
                .prop("readOnly", &self.read_only, context)
                .await?
                .prop_map("rows", &self.rows, context, positive)
                .await?
                .prop_map("cols", &self.cols, context, positive)
                .await?
                .prop("autosize", &self.autosize, context)
                .await?
                .prop("grammarlyDisabled", &self.grammarly_disabled, context)
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::String(self.default.resolve(context).await?)) })
    }

    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(to_text(value)) })
    }

    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(if value == "" { Value::Null } else { value }) })
    }

    fn has_default(&self) -> bool {
        self.default.value().is_none_or(|text| !text.is_empty())
    }

    fn json_schema(&self, required: bool) -> Value {
        self.lengths.json_schema(required)
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let Some(text) = value.as_str().or_else(|| value.is_null().then_some("")) else {
                return Ok(Some(field.validation_message(
                    "string",
                    "The :attribute field must be a string.",
                )));
            };
            if text.trim().is_empty() {
                return Ok(field.required_error(&Value::Null));
            }

            self.lengths
                .error(context, field, Some(text.chars().count()), false)
                .await
        })
    }
}
