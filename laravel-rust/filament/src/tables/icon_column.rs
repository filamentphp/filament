use std::slice;

use serde_json::{Map, Value};

use super::Column;
use super::column::column_context;
use crate::expression::blank;
use crate::forms::SelectOption;
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, browser_number};
use crate::resources::AttributeName;
use crate::{Attributes, Color, Context, IconSize};

/// Displays each value of a cell as an icon. A `true` or `false` value shows a check or cross
/// unless `boolean(false)` is set, and a value without an icon shows nothing.
///
/// Icon, color, size, tooltip and boolean callbacks run once for each value, which they read
/// with [`Context::column_state`], and read the row with [`Context::column_record`].
#[derive(Debug)]
pub struct IconColumn<A = Context> {
    column: Column<A>,
}

impl<A> IconColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self::from_column(Column::custom(name, "icon-column"))
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label and
    /// enum presentation. It's sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_attribute(case, "icon-column"))
    }

    /// Shows the value of the attribute that `case` describes on the link to a relationship
    /// table's owner, with the attribute's label. It's shown only when the attribute's view
    /// decision allows it on the owner.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        Self::from_column(Column::custom_from_pivot_attribute(case, "icon-column"))
    }

    fn from_column(mut column: Column<A>) -> Self {
        column.cell.icon = Some(Box::default());
        Self { column }
    }

    fn settings(&mut self) -> &mut IconSettings {
        self.column.cell.icon.get_or_insert_default()
    }

    /// Sets the icon of each value, replacing an enum's.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings().style.icon = Some(icon.into().optional());
        self
    }

    /// Removes the icon this column or an enum supplies. A boolean value still shows its check or
    /// cross.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.settings().style.icon = Some(Prop::fixed(None));
        self
    }

    /// Sets the color of each icon, replacing an enum's.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings().style.color = Some(color.into().optional());
        self
    }

    /// Removes the color, including one supplied by an enum.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.settings().style.color = Some(Prop::fixed(None));
        self
    }

    /// Sets each icon's size. Defaults to [`IconSize::Large`].
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.settings().size = Some(size.into());
        self
    }

    /// Sets whether each value shows a check or cross for its truth. Without it, only a `true`
    /// or `false` value does.
    #[must_use]
    pub fn boolean(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings().boolean = Some(condition.into());
        self
    }

    /// Enables boolean display and replaces the check for a true value.
    #[must_use]
    pub fn true_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings().when_true.icon = Some(icon.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display without an icon for true values.
    #[must_use]
    pub fn without_true_icon(mut self) -> Self {
        self.settings().when_true.icon = Some(Prop::fixed(None));
        self.boolean(true)
    }

    /// Enables boolean display and replaces the cross for a false value.
    #[must_use]
    pub fn false_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.settings().when_false.icon = Some(icon.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display without an icon for false values.
    #[must_use]
    pub fn without_false_icon(mut self) -> Self {
        self.settings().when_false.icon = Some(Prop::fixed(None));
        self.boolean(true)
    }

    /// Enables boolean display and replaces the `Color::Success` of true values.
    #[must_use]
    pub fn true_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings().when_true.color = Some(color.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display and restores the default color for true values.
    #[must_use]
    pub fn without_true_color(mut self) -> Self {
        self.settings().when_true.color = None;
        self.boolean(true)
    }

    /// Enables boolean display and replaces the `Color::Danger` of false values.
    #[must_use]
    pub fn false_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.settings().when_false.color = Some(color.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display and restores the default color for false values.
    #[must_use]
    pub fn without_false_color(mut self) -> Self {
        self.settings().when_false.color = None;
        self.boolean(true)
    }

    /// Shows text on hover and keyboard focus, which screen readers read in place of the value.
    /// Empty text shows none.
    #[must_use]
    pub fn tooltip(mut self, tooltip: impl Into<Prop<String>>) -> Self {
        self.settings().tooltip = Some(tooltip.into());
        self
    }

    /// Sets whether the icons wrap onto more lines. Defaults to `false`.
    #[must_use]
    pub fn wrap(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.settings().wrap = wrap.into();
        self
    }

    /// Sets whether each icon of a list sits on its own line.
    #[must_use]
    pub fn list_with_line_breaks(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.settings().list_with_line_breaks = enabled.into();
        self
    }
}

crate::column_builders!(@base IconColumn);
crate::column_builders!(@placeholder IconColumn);
crate::column_builders!(@click IconColumn);

impl<A> From<IconColumn<A>> for Column<A> {
    fn from(column: IconColumn<A>) -> Self {
        column.column
    }
}

/// The settings an [`IconColumn`] adds to its [`Column`].
pub(super) struct IconSettings {
    style: TextStyle,
    /// `None` treats only `true` and `false` values as booleans.
    boolean: Option<Prop<bool>>,
    when_true: TextStyle,
    when_false: TextStyle,
    size: Option<Prop<IconSize>>,
    tooltip: Option<Prop<String>>,
    wrap: Prop<bool>,
    list_with_line_breaks: Prop<bool>,
}

impl Default for IconSettings {
    fn default() -> Self {
        Self {
            style: TextStyle::default(),
            boolean: None,
            when_true: TextStyle::default(),
            when_false: TextStyle::default(),
            size: None,
            tooltip: None,
            wrap: false.into(),
            list_with_line_breaks: false.into(),
        }
    }
}

impl IconSettings {
    /// Whether any setting is an application callback, which may read the record.
    pub(super) fn uses_callbacks(&self) -> bool {
        !([&self.style, &self.when_true, &self.when_false]
            .into_iter()
            .all(TextStyle::is_local)
            && self.boolean.as_ref().is_none_or(Prop::is_local)
            && self.size.as_ref().is_none_or(Prop::is_local)
            && self.tooltip.as_ref().is_none_or(Prop::is_local)
            && self.wrap.is_local()
            && self.list_with_line_breaks.is_local())
    }

    /// The cell's props, or `None` when it has no value: null, blank text or a list of blank
    /// values. Settings at their defaults are left out.
    pub(super) async fn render(
        &self,
        context: &Context,
        state: Value,
        options: &[SelectOption],
    ) -> laravel::Result<Option<Map<String, Value>>> {
        let state = match state {
            Value::Array(values) => {
                Value::Array(values.into_iter().filter(|value| !blank(value)).collect())
            }
            value => value,
        };
        if blank(&state) {
            return Ok(None);
        }

        let context = column_context(context, &state);
        let values = match &state {
            Value::Array(values) => values.as_slice(),
            value => slice::from_ref(value),
        };
        let mut items = Vec::with_capacity(values.len());
        for value in values {
            if let Some(item) = self
                .item(&context, value, option_for(options, value))
                .await?
            {
                items.push(Value::Object(item));
            }
        }
        let mut props = Map::from_iter([("items".to_owned(), Value::Array(items))]);
        for (name, setting) in [
            ("wrap", &self.wrap),
            ("listWithLineBreaks", &self.list_with_line_breaks),
        ] {
            if setting.resolve(&context).await? {
                props.insert(name.to_owned(), Value::Bool(true));
            }
        }
        Ok(Some(props))
    }

    /// One icon, or `None` when the value displays none. A boolean sends its truth, so the
    /// browser supplies the default icon, color and text. Other values send their text.
    async fn item(
        &self,
        context: &Context,
        value: &Value,
        option: Option<&SelectOption>,
    ) -> laravel::Result<Option<Map<String, Value>>> {
        if value.is_array() || value.is_object() {
            return Err(laravel::Error::msg(
                "a table cell needs a scalar value or null",
            ));
        }
        let context = column_context(context, value);
        let boolean = match &self.boolean {
            Some(boolean) => boolean.resolve(&context).await?,
            None => value.is_boolean(),
        };
        let mut icon = self
            .style
            .icon(option)
            .resolve(&context)
            .await?
            .filter(|name| !name.trim().is_empty());
        let mut color = self.style.color(option).resolve(&context).await?;
        let truth = is_true(value);

        if boolean {
            let fallback = if truth {
                &self.when_true
            } else {
                &self.when_false
            };
            if icon.is_none()
                && let Some(fallback) = &fallback.icon
            {
                let Some(name) = fallback.resolve(&context).await? else {
                    return Ok(None);
                };
                icon = Some(name).filter(|name| !name.trim().is_empty());
            }
            if color.is_none()
                && let Some(fallback) = &fallback.color
            {
                color = fallback.resolve(&context).await?;
            }
        } else if icon.is_none() {
            return Ok(None);
        }

        let state = if boolean {
            Value::Bool(truth)
        } else if let Some(option) = option {
            Value::String(option.label().into_owned())
        } else {
            browser_number(value.clone())
        };
        let mut item = Map::from_iter([("state".to_owned(), state)]);
        if boolean {
            item.insert("boolean".to_owned(), Value::Bool(true));
        }
        if let Some(icon) = icon {
            item.insert("icon".to_owned(), Value::String(icon));
        }
        if let Some(color) = color {
            item.insert("color".to_owned(), serde_json::to_value(color)?);
        }
        if let Some(size) = &self.size {
            item.insert(
                "size".to_owned(),
                serde_json::to_value(size.resolve(&context).await?)?,
            );
        }
        if let Some(tooltip) = &self.tooltip {
            let tooltip = tooltip.resolve(&context).await?;
            if !tooltip.trim().is_empty() {
                item.insert("tooltip".to_owned(), Value::String(tooltip));
            }
        }
        Ok(Some(item))
    }
}

/// Whether a boolean item is true. `false`, `0` and `"0"` are false.
fn is_true(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(number) => number.as_f64() != Some(0.0),
        Value::String(text) => !text.is_empty() && text != "0",
        _ => false,
    }
}
