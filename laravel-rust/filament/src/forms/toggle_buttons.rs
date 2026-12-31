use std::collections::BTreeMap;
use std::slice;

use serde_json::{Value, json};

use super::option_builders::{
    browser_list, distinct_choices, grid_props, has_invalid_option, invalid_option, option_builders,
};
use super::option_disabling::OptionDisabling;
use super::select::{boolean_text, fixed_values, submitted_choice, submitted_choices};
use super::{BoxFuture, Field, FieldBase, FieldName, ResolvedField, SelectOption, to_text};
use crate::props::{Prop, Props};
use crate::schemas::Responsive;
use crate::{Attribute, Attributes, Color, Context, GridDirection, HasLabel, Size};

const OPTION_ERROR: &str = "toggle button options cannot contain groups or empty values";
const BOOLEAN_TRUE_LABEL: &str = "filament-forms::components.toggle_buttons.boolean.true";
const BOOLEAN_FALSE_LABEL: &str = "filament-forms::components.toggle_buttons.boolean.false";
const BOOLEAN_TRUE_ICON: &str = "forms::components.toggle-buttons.boolean.true";
const BOOLEAN_FALSE_ICON: &str = "forms::components.toggle-buttons.boolean.false";

/// Colors by option value, such as `[("draft", Color::Info)]`.
impl<K: Into<String>, const N: usize> From<[(K, Color); N]> for Prop<BTreeMap<String, Color>> {
    fn from(colors: [(K, Color); N]) -> Self {
        Self::fixed(
            colors
                .into_iter()
                .map(|(value, color)| (value.into(), color))
                .collect(),
        )
    }
}

impl From<BTreeMap<String, Color>> for Prop<BTreeMap<String, Color>> {
    fn from(colors: BTreeMap<String, Color>) -> Self {
        Self::fixed(colors)
    }
}

/// Buttons for choosing one option, or several with [`multiple()`](Self::multiple). Its state is
/// one option value or `null`, or a list of option values.
#[derive(Clone, Debug)]
pub struct ToggleButtons {
    field: FieldBase,
    options: Prop<Vec<SelectOption>>,
    boolean_labels: Option<(Prop<String>, Prop<String>)>,
    colors: Prop<BTreeMap<String, Color>>,
    icons: Prop<BTreeMap<String, String>>,
    tooltips: Prop<BTreeMap<String, String>>,
    disabling: OptionDisabling,
    multiple: Prop<bool>,
    inline: Prop<bool>,
    grouped: Prop<bool>,
    full_width: Prop<bool>,
    hidden_button_labels: Prop<bool>,
    size: Prop<Size>,
    columns: Responsive<usize>,
    grid_direction: Option<Prop<GridDirection>>,
}

field_builders!(ToggleButtons);
option_builders!(ToggleButtons, without_descriptions);

impl ToggleButtons {
    /// Creates toggle buttons for the form value `name`, with no option selected.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("toggle-buttons", name),
            options: Prop::fixed(Vec::new()),
            boolean_labels: None,
            colors: Prop::fixed(BTreeMap::new()),
            icons: Prop::fixed(BTreeMap::new()),
            tooltips: Prop::fixed(BTreeMap::new()),
            disabling: OptionDisabling::default(),
            multiple: false.into(),
            inline: false.into(),
            grouped: false.into(),
            full_width: false.into(),
            hidden_button_labels: false.into(),
            size: Size::Medium.into(),
            columns: Responsive::default(),
            grid_direction: None,
        }
    }

    /// Creates toggle buttons for the form value that `case` describes, with the attribute's
    /// label, rules and options. Settings you call afterwards replace the attribute's, and
    /// `rules()` adds to its rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let field = super::from_attribute(case, Self::new);
        match field
            .field
            .attribute_case()
            .and_then(Attribute::option_list)
            .cloned()
        {
            Some(options) => field.options(options),
            None => field,
        }
    }

    /// Creates toggle buttons for a value stored on the link to the owner of a related record
    /// action, as [`from_pivot_attribute`](super::from_pivot_attribute) describes, with the
    /// attribute's options. Its state path is `pivot.` and the attribute's name.
    ///
    /// # Panics
    /// Panics unless the attribute defines its options, since the field's subject is the related
    /// record, not the link.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        let field = super::from_pivot_attribute(case, Self::new);
        let attribute = field.field.attribute_case().expect("a pivot attribute");
        let options = attribute.option_list().cloned().unwrap_or_else(|| {
            panic!(
                "define the options of pivot attribute [{}] on the attribute",
                attribute.name()
            )
        });
        field.options(options)
    }

    /// Sets the choices as `(value, label)` pairs, individual [`SelectOption`]s or an enum's
    /// variants, such as `ShippingStatus::VARIANTS`, a closure that loads them from the
    /// [`Context`], or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// Replaces [`boolean()`](Self::boolean) and submits each chosen option's own value after
    /// validating its text. Options never show descriptions.
    #[must_use]
    pub fn options(mut self, options: impl Into<Prop<Vec<SelectOption>>>) -> Self {
        self.options = options.into();
        self.boolean_labels = None;
        self
    }

    /// Replaces the options with Yes and No, submitting `true`, `false` or `null`, in green and
    /// red with check and cross icons, which later [`colors()`](Self::colors) and
    /// [`icons()`](Self::icons) calls replace.
    #[must_use]
    pub fn boolean(mut self) -> Self {
        self.options = Prop::fixed(Vec::new());
        self.boolean_labels = Some((
            Prop::translated(BOOLEAN_TRUE_LABEL),
            Prop::translated(BOOLEAN_FALSE_LABEL),
        ));
        self.colors = [("1", Color::Success), ("0", Color::Danger)].into();
        self.icons = [("1", BOOLEAN_TRUE_ICON), ("0", BOOLEAN_FALSE_ICON)].into();
        self
    }

    /// Replaces the Yes label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_true_label(mut self, label: impl Into<String>) -> Self {
        if let Some((yes, _)) = &mut self.boolean_labels {
            *yes = Prop::fixed(label.into());
        }
        self
    }

    /// Replaces the No label of [`boolean()`](Self::boolean).
    #[must_use]
    pub fn boolean_false_label(mut self, label: impl Into<String>) -> Self {
        if let Some((_, no)) = &mut self.boolean_labels {
            *no = Prop::fixed(label.into());
        }
        self
    }

    /// Sets whether the user can select several options, submitting a list of their values:
    /// a `bool` or a closure that works it out from the [`Context`].
    #[must_use]
    pub fn multiple(mut self, multiple: impl Into<Prop<bool>>) -> Self {
        self.multiple = multiple.into();
        self
    }

    /// Sets whether the buttons sit beside one another instead of in a grid.
    #[must_use]
    pub fn inline(mut self, inline: impl Into<Prop<bool>>) -> Self {
        self.inline = inline.into();
        self
    }

    /// Sets whether the buttons join into one compact row.
    #[must_use]
    pub fn grouped(mut self, grouped: impl Into<Prop<bool>>) -> Self {
        self.grouped = grouped.into();
        self
    }

    /// Sets whether the buttons stretch across the field's width.
    #[must_use]
    pub fn full_width(mut self, full_width: impl Into<Prop<bool>>) -> Self {
        self.full_width = full_width.into();
        self
    }

    /// Sets whether the buttons show only their icons. Screen readers still read each label.
    #[must_use]
    pub fn hidden_button_labels(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden_button_labels = hidden.into();
        self
    }

    /// Sets the size of every button, [`Size::Medium`] by default.
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<Size>>) -> Self {
        self.size = size.into();
        self
    }

    /// Sets the color of each button by option value: pairs, a map, or a closure that works
    /// them out from the [`Context`]. A selected button uses its color, or the primary color if
    /// it has none, and unselected buttons are gray. A nonempty map replaces the colors of an
    /// enum's variants.
    #[must_use]
    pub fn colors(mut self, colors: impl Into<Prop<BTreeMap<String, Color>>>) -> Self {
        self.colors = colors.into();
        self
    }

    /// Sets the icon of each button by option value, such as
    /// `[("draft", Heroicon::OutlinedPencil)]`, as [`colors()`](Self::colors) takes them. A
    /// nonempty map replaces the icons of an enum's variants.
    #[must_use]
    pub fn icons(mut self, icons: impl Into<Prop<BTreeMap<String, String>>>) -> Self {
        self.icons = icons.into();
        self
    }

    /// Sets the plain text tooltip of each button by option value: pairs, a map, or a closure
    /// that works them out from the [`Context`]. An empty text shows none.
    #[must_use]
    pub fn tooltips(mut self, tooltips: impl Into<Prop<BTreeMap<String, String>>>) -> Self {
        self.tooltips = tooltips.into();
        self
    }

    /// The options before disabling, with their enum variants.
    async fn unchecked_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        let options = if let Some((yes, no)) = &self.boolean_labels {
            vec![
                SelectOption::new("1", yes.resolve(context).await?),
                SelectOption::new("0", no.resolve(context).await?),
            ]
        } else {
            self.options.resolve(context).await?
        };
        if options.iter().any(invalid_option) {
            return Err(laravel::Error::msg(OPTION_ERROR));
        }
        Ok(options)
    }

    async fn loaded_options(&self, context: &Context) -> laravel::Result<Vec<SelectOption>> {
        let options = self.unchecked_options(context).await?;
        self.shown_options(context, options).await
    }

    /// `options` with the disabled ones marked, without descriptions, which buttons have no room
    /// for.
    async fn shown_options(
        &self,
        context: &Context,
        options: Vec<SelectOption>,
    ) -> laravel::Result<Vec<SelectOption>> {
        let mut options = self
            .disabling
            .apply(context, &self.field.name, options)
            .await?;
        for option in &mut options {
            option.description = None;
        }
        Ok(options)
    }

    /// `value` as the text the browser holds for a single choice, or `null`.
    fn browser_value(&self, value: Value) -> Value {
        match value {
            Value::Bool(_) if self.boolean_labels.is_some() => boolean_text(value),
            Value::String(text) if !text.is_empty() => Value::String(text),
            Value::Number(_) | Value::Bool(_) => to_text(value),
            _ => Value::Null,
        }
    }
}

impl Field for ToggleButtons {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn supports_local_items(&self) -> bool {
        self.options.is_local()
            && self.disabling.is_local()
            && self.multiple.is_local()
            && self.colors.is_local()
            && self.icons.is_local()
            && self.tooltips.is_local()
            && self.inline.is_local()
            && self.grouped.is_local()
            && self.full_width.is_local()
            && self.hidden_button_labels.is_local()
            && self.size.is_local()
            && self.grid_direction.as_ref().is_none_or(Prop::is_local)
    }

    fn depends_on_sibling_items(&self) -> bool {
        self.disabling.siblings
    }

    fn has_fixed_default(&self) -> bool {
        self.field
            .default
            .as_ref()
            .is_none_or(|default| default.value().is_some())
            && self.multiple.value().is_some()
    }

    fn props<'a>(&'a self, context: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let options = self.unchecked_options(context).await?;
            let colors = enum_setting(self.colors.resolve(context).await?, &options, |case| {
                case.color()
            });
            let mut icons = enum_setting(self.icons.resolve(context).await?, &options, |case| {
                case.icon()
            });
            icons.retain(|_, icon| !icon.is_empty());
            let mut tooltips = self.tooltips.resolve(context).await?;
            tooltips.retain(|_, tooltip| !tooltip.is_empty());

            let options = self.shown_options(context, options).await?;
            let props = if self.disabling.configured() {
                Props::new().insert("options", options)
            } else {
                Props::new().resolved("options", options, &self.options, context)
            };

            grid_props(props, &self.columns, self.grid_direction.as_ref(), context)
                .await?
                .insert("colors", colors)
                .insert("icons", icons)
                .insert("tooltips", tooltips)
                .prop("multiple", &self.multiple, context)
                .await?
                .prop("inline", &self.inline, context)
                .await?
                .prop("grouped", &self.grouped, context)
                .await?
                .prop("fullWidth", &self.full_width, context)
                .await?
                .prop("hiddenButtonLabels", &self.hidden_button_labels, context)
                .await?
                .prop("size", &self.size, context)
                .await
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        self.browser_state(context, Value::Null)
    }

    /// A filled number or boolean becomes its option's text, `"1"` or `"0"` for a bool in
    /// [`ToggleButtons::boolean`]. A single choice holds the first value of a list. A multiple
    /// choice holds a list with each repeated text once, and a single value becomes a list of
    /// it. Other items are left for validation to reject.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if !self.multiple.resolve(context).await? {
                // A list from a dynamic `multiple()` keeps its first choice, as in a select.
                let value = match value {
                    Value::Array(items) => items.into_iter().next().unwrap_or(Value::Null),
                    value => value,
                };
                return Ok(self.browser_value(value));
            }

            Ok(browser_list(value, |item| match item {
                Value::Number(_) | Value::Bool(_) => self.browser_value(item),
                item => item,
            }))
        })
    }

    /// A multiple choice the browser still holds as `null` submits an empty list, and a single
    /// choice without a value, `""`, submits `null`.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match value {
                Value::Null if self.multiple.resolve(context).await? => Value::Array(Vec::new()),
                Value::String(text)
                    if text.is_empty() && !self.multiple.resolve(context).await? =>
                {
                    Value::Null
                }
                value => value,
            })
        })
    }

    /// Each chosen value becomes its option's [`SelectOption::key`], such as a number or an
    /// enum's variant, or a bool for [`ToggleButtons::boolean`]. It converts after validation, so
    /// rules compare the text the browser holds.
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            if self.boolean_labels.is_some() {
                let boolean = |item: Value| match item.as_str() {
                    Some("1") => Value::Bool(true),
                    Some("0") => Value::Bool(false),
                    _ => item,
                };
                return Ok(match value {
                    Value::Array(items) => Value::Array(items.into_iter().map(boolean).collect()),
                    value => boolean(value),
                });
            }

            Ok(match value {
                Value::String(_) => submitted_choice(value, self.loaded_options(context).await?),
                Value::Array(items) if !items.is_empty() => Value::Array(submitted_choices(
                    items,
                    self.loaded_options(context).await?,
                )),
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
            let invalid = || {
                Ok(Some(field.validation_message(
                    "in",
                    "The selected :attribute is invalid.",
                )))
            };
            let multiple = self.multiple.resolve(context).await?;
            let values = match value {
                Value::Null => &[][..],
                Value::String(text) if text.is_empty() && !multiple => &[][..],
                Value::String(_) if !multiple => slice::from_ref(value),
                Value::Array(values) if multiple => values.as_slice(),
                _ => return invalid(),
            };

            if values.is_empty() {
                return Ok(field.required_error(&Value::Null));
            }

            let enabled = self.enabled_options(context).await?;
            match distinct_choices(values, enabled.len()) {
                Some(chosen) if chosen.iter().all(|text| enabled.contains_key(*text)) => Ok(None),
                _ => invalid(),
            }
        })
    }

    fn inspected_settings(&self) -> Vec<(&'static str, &Prop<bool>)> {
        vec![
            ("required", &self.field.required),
            ("hidden", &self.field.hidden),
            ("disabled", &self.field.disabled),
            ("multiple", &self.multiple),
        ]
    }

    /// Lists fixed options. A required multiple choice needs at least one.
    fn json_schema(&self, required: bool) -> Value {
        let mut value = json!({"type": "string"});
        if let Some(values) = fixed_values(
            self.options.value().map(Vec::as_slice),
            self.boolean_labels.is_some(),
        ) {
            value["enum"] = json!(values);
        }

        let mut list = json!({"type": "array", "items": value.clone(), "uniqueItems": true});
        if required {
            list["minItems"] = json!(1);
        }
        match self.multiple.value() {
            Some(false) => value,
            Some(true) => list,
            None => json!({"anyOf": [value, list]}),
        }
    }

    fn validate(&self) -> Result<(), Vec<String>> {
        let mut problems = Vec::new();

        if self
            .options
            .value()
            .is_some_and(|options| options.iter().any(invalid_option))
            || self
                .options
                .expression_node_at(&[])
                .as_ref()
                .is_some_and(has_invalid_option)
        {
            problems.push(OPTION_ERROR.to_owned());
        }

        for (is_expression, method) in [
            (self.multiple.is_expression(), "multiple"),
            (self.colors.is_expression(), "colors"),
            (self.icons.is_expression(), "icons"),
            (self.tooltips.is_expression(), "tooltips"),
        ] {
            if is_expression {
                problems.push(format!(
                    "{method}() takes a fixed value or a closure, not an expression"
                ));
            }
        }

        if problems.is_empty() {
            Ok(())
        } else {
            Err(problems)
        }
    }
}

/// `setting`, or when it's empty, the setting of each option's enum variant.
fn enum_setting<T>(
    setting: BTreeMap<String, T>,
    options: &[SelectOption],
    variant_setting: impl Fn(&dyn HasLabel) -> Option<T>,
) -> BTreeMap<String, T> {
    if !setting.is_empty() {
        return setting;
    }

    let mut result = BTreeMap::new();
    for option in options {
        if !result.contains_key(&option.value)
            && let Some(value) = option.variant().and_then(&variant_setting)
        {
            result.insert(option.value.clone(), value);
        }
    }
    result
}
