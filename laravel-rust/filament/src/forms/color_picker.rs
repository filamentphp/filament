use serde::Serialize;
use serde_json::{Value, json};

use super::text_input::DEFAULT_COPY_MESSAGE;
use super::{Affixes, BoxFuture, Field, FieldBase, FieldName, ResolvedField, to_text};
use crate::props::{Prop, Props, non_empty};
use crate::{Attributes, Context, HtmlString};

/// The format a [`ColorPicker`] writes the colors it picks in.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum ColorFormat {
    /// HEX, such as `#3b82f6`.
    #[default]
    Hex,
    /// HSL, such as `hsl(210, 80%, 50%)`.
    Hsl,
    /// RGB, such as `rgb(59, 130, 246)`.
    Rgb,
    /// RGBA, such as `rgba(59, 130, 246, 0.5)`, the only format with transparency.
    Rgba,
}

impl From<ColorFormat> for Prop<ColorFormat> {
    fn from(format: ColorFormat) -> Self {
        Self::fixed(format)
    }
}

/// A color users can choose below a [`ColorPicker`], saved exactly as written. Converts from a
/// color, such as `"#111827"`, which is its own label, or a color and its label, such as
/// `("#ef4444", "Red")`.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ColorPickerPreset {
    color: String,
    label: String,
}

impl ColorPickerPreset {
    /// A preset of `color`, labelled with the color itself until [`label()`](Self::label) sets
    /// one.
    #[must_use]
    pub fn new(color: impl Into<String>) -> Self {
        let color = color.into();
        Self {
            label: color.clone(),
            color,
        }
    }

    /// Sets the name shown on hover and announced by screen readers.
    #[must_use]
    pub fn label(mut self, label: impl Into<String>) -> Self {
        self.label = label.into();
        self
    }
}

impl From<&str> for ColorPickerPreset {
    fn from(color: &str) -> Self {
        Self::new(color)
    }
}

impl From<String> for ColorPickerPreset {
    fn from(color: String) -> Self {
        Self::new(color)
    }
}

impl<K: Into<String>, V: Into<String>> From<(K, V)> for ColorPickerPreset {
    fn from((color, label): (K, V)) -> Self {
        Self::new(color).label(label)
    }
}

impl<P: Into<ColorPickerPreset>> From<Vec<P>> for Prop<Vec<ColorPickerPreset>> {
    fn from(presets: Vec<P>) -> Self {
        Self::fixed(presets.into_iter().map(Into::into).collect())
    }
}

impl<P: Into<ColorPickerPreset>, const N: usize> From<[P; N]> for Prop<Vec<ColorPickerPreset>> {
    fn from(presets: [P; N]) -> Self {
        Self::fixed(presets.into_iter().map(Into::into).collect())
    }
}

/// A text input with a panel for picking a color. Its state is the color as text in its
/// [format](ColorFormat), or `null`.
#[derive(Clone, Debug)]
pub struct ColorPicker {
    field: FieldBase,
    default: Prop<String>,
    format: Prop<ColorFormat>,
    placeholder: Prop<String>,
    affixes: Affixes,
    read_only: Prop<bool>,
    preset_colors: Prop<Vec<ColorPickerPreset>>,
    eye_dropper: Prop<bool>,
    copyable: Prop<bool>,
    copy_message: Prop<String>,
    loading_placeholder: Prop<Option<HtmlString>>,
}

crate::field_builders!(ColorPicker, own_default);
crate::affix_builders!(ColorPicker, affixes);

impl ColorPicker {
    /// Creates a color picker for the form value `name`, which writes HEX colors.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("color-picker", name),
            default: Prop::fixed(String::new()),
            format: Prop::fixed(ColorFormat::Hex),
            placeholder: Prop::fixed(String::new()),
            affixes: Affixes::default(),
            read_only: Prop::fixed(false),
            preset_colors: Prop::fixed(Vec::new()),
            eye_dropper: Prop::fixed(false),
            copyable: Prop::fixed(false),
            copy_message: Prop::translated(DEFAULT_COPY_MESSAGE),
            loading_placeholder: Prop::fixed(None),
        }
    }

    /// Creates a color picker for the form value that `case` describes, with the attribute's
    /// label and rules. Settings you call afterwards replace the attribute's, and `rules()` adds
    /// to its rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Creates a color picker for a value stored on the link to the owner of a related record
    /// action, as [`from_pivot_attribute`](super::from_pivot_attribute) describes. Its state
    /// path is `pivot.` and the attribute's name.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        super::from_pivot_attribute(case, Self::new)
    }

    /// Sets the format the panel writes colors in: a [`ColorFormat`], or a closure that
    /// works it out from the [`Context`] each time the form renders.
    #[must_use]
    pub fn format(mut self, format: impl Into<Prop<ColorFormat>>) -> Self {
        self.format = format.into();
        self
    }

    /// Writes HEX colors, such as `#3b82f6`, as [`ColorFormat::Hex`] does.
    #[must_use]
    pub fn hex(self) -> Self {
        self.format(ColorFormat::Hex)
    }

    /// Writes HSL colors, such as `hsl(210, 80%, 50%)`, as [`ColorFormat::Hsl`] does.
    #[must_use]
    pub fn hsl(self) -> Self {
        self.format(ColorFormat::Hsl)
    }

    /// Writes RGB colors, such as `rgb(59, 130, 246)`, as [`ColorFormat::Rgb`] does.
    #[must_use]
    pub fn rgb(self) -> Self {
        self.format(ColorFormat::Rgb)
    }

    /// Writes RGBA colors, such as `rgba(59, 130, 246, 0.5)`, as [`ColorFormat::Rgba`]
    /// does, with an opacity slider in the panel.
    #[must_use]
    pub fn rgba(self) -> Self {
        self.format(ColorFormat::Rgba)
    }

    /// Sets the value the picker starts with when the form has none: text, or a closure that
    /// works it out from the [`Context`].
    #[must_use]
    pub fn default(mut self, value: impl Into<Prop<String>>) -> Self {
        self.default = value.into();
        self
    }

    /// Sets the text shown in the empty input: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text
    /// shows none.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = placeholder.into();
        self
    }

    /// Lets the user focus and copy the value but not change it: a flag, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. It's still
    /// submitted and validated as usual.
    #[must_use]
    pub fn read_only(mut self, read_only: impl Into<Prop<bool>>) -> Self {
        self.read_only = read_only.into();
        self
    }

    /// Lists colors below the picker that the user can choose, such as
    /// `[("#ef4444", "Red"), ("#3b82f6", "Blue")]` or `["#111827"]`, where a color without a
    /// label is its own: a list of [`ColorPickerPreset`]s or what converts to them, or a closure
    /// that works it out from the [`Context`] each time the form renders. Each call replaces the
    /// list.
    #[must_use]
    pub fn preset_colors(mut self, colors: impl Into<Prop<Vec<ColorPickerPreset>>>) -> Self {
        self.preset_colors = colors.into();
        self
    }

    /// Shows a button that picks a color from the screen, in browsers that support it: a flag, a
    /// closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn eye_dropper(mut self, eye_dropper: impl Into<Prop<bool>>) -> Self {
        self.eye_dropper = eye_dropper.into();
        self
    }

    /// Shows a button that copies the color to the clipboard, as
    /// [`eye_dropper()`](Self::eye_dropper) takes it.
    #[must_use]
    pub fn copyable(mut self, copyable: impl Into<Prop<bool>>) -> Self {
        self.copyable = copyable.into();
        self
    }

    /// Sets the message shown after copying, `"Copied"` by default: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text
    /// shows the default.
    #[must_use]
    pub fn copy_message(mut self, message: impl Into<Prop<String>>) -> Self {
        self.copy_message = message.into();
        self
    }

    /// Shows trusted HTML while the picker loads: an [`HtmlString`], or a closure that works it
    /// out from the [`Context`], returning `None` for the default.
    #[must_use]
    pub fn loading_placeholder(mut self, html: impl Into<Prop<Option<HtmlString>>>) -> Self {
        self.loading_placeholder = html.into();
        self
    }
}

impl Field for ColorPicker {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn shows_conflict_values<'a>(&'a self, _: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async { Ok(true) })
    }

    fn supports_local_items(&self) -> bool {
        self.format.is_local()
            && self.placeholder.is_local()
            && self.affixes.is_local()
            && self.read_only.is_local()
            && self.preset_colors.is_local()
            && self.eye_dropper.is_local()
            && self.copyable.is_local()
            && self.copy_message.is_local()
            && self.loading_placeholder.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut props = self.affixes.props(Props::new(), context).await?;
            if self.field.has_state_cleanup() {
                props = props.insert("hasStateCleanup", true);
            }
            let loading_placeholder = self.loading_placeholder.resolve(context).await?;

            Ok(props
                .prop("format", &self.format, context)
                .await?
                .prop_map("placeholder", &self.placeholder, context, non_empty)
                .await?
                .prop("readOnly", &self.read_only, context)
                .await?
                .prop("presetColors", &self.preset_colors, context)
                .await?
                .prop("eyeDropper", &self.eye_dropper, context)
                .await?
                .prop("copyable", &self.copyable, context)
                .await?
                .prop_map("copyMessage", &self.copy_message, context, |message| {
                    non_empty(message)
                        .unwrap_or_else(|| crate::localization::get(DEFAULT_COPY_MESSAGE))
                })
                .await?
                .insert(
                    "loadingPlaceholder",
                    loading_placeholder.as_ref().map(HtmlString::as_str),
                ))
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(Value::String(self.default.resolve(context).await?)) })
    }

    /// A number becomes text. Anything else is unchanged, so it fails validation.
    fn browser_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Number(_) => to_text(value),
                value => value,
            })
        })
    }

    /// An empty text submits as `null`.
    fn submitted_state<'a>(&'a self, _: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(if value == "" { Value::Null } else { value }) })
    }

    fn has_default(&self) -> bool {
        self.default.value().is_none_or(|text| !text.is_empty())
    }

    fn json_schema(&self, required: bool) -> Value {
        // Empty optional text is submitted as `null`.
        if required {
            json!({"type": "string", "minLength": 1})
        } else {
            json!({"type": "string"})
        }
    }

    /// Checks only that the color is text, and present when required. The application's rules,
    /// such as `hex_color()`, check its format.
    fn validate_state<'a>(
        &'a self,
        _: &'a Context,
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

            Ok(if text.trim().is_empty() {
                field.required_error(&Value::Null)
            } else {
                None
            })
        })
    }
}
