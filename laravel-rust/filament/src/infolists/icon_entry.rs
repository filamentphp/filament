use std::any::TypeId;

use serde_json::Value;

use super::Entry;
use super::entry::{Settings, item_context};
use crate::has_label::{TextStyle, option_for};
use crate::props::{Prop, Props, browser_number, non_empty};
use crate::resources::AttributeName;
use crate::schemas::{Component, CustomComponent};
use crate::{Attribute, Attributes, Color, Context, IconSize};

/// Displays a labelled value or list of values as icons. Each icon's callbacks read the
/// original value from [`Context::entry_state`], even when an enum supplies the label.
#[derive(Clone, Debug)]
pub struct IconEntry {
    component: Entry,
}

crate::entry_builders!(IconEntry);
super::list_builders!(IconEntry, icon_mut);

impl IconEntry {
    /// Selects a path or typed model column. A `bool` or `Option<bool>` column enables
    /// [`Self::boolean`]. A boolean value in a JSON subject alone does not.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank, or a column is ambiguous.
    #[must_use]
    pub fn new(path: impl Into<AttributeName<String>>) -> Self {
        Self::custom(path, CustomComponent::new("icon-entry", ()))
    }

    /// Selects the field, label, boolean type and enum presentation of an attribute.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let component = Entry::custom_from_attribute(case, CustomComponent::new("icon-entry", ()));
        let kind = component.attribute_case().and_then(Attribute::value_type);
        Self { component }.boolean(kind == Some(TypeId::of::<bool>()))
    }

    /// Adds the icon entry's settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics under the same conditions as [`Self::new`].
    #[must_use]
    pub fn custom(path: impl Into<AttributeName<String>>, component: CustomComponent) -> Self {
        let path = path.into();
        #[cfg(feature = "database")]
        let boolean = path.value_type.is_some_and(|kind| {
            kind == TypeId::of::<bool>() || kind == TypeId::of::<Option<bool>>()
        });
        #[cfg(not(feature = "database"))]
        let boolean = false;

        Self {
            component: Entry::custom(path.name, component),
        }
        .boolean(boolean)
    }

    /// Sets each icon's size. Defaults to [`IconSize::Large`].
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<IconSize>>) -> Self {
        self.component.icon_mut().size = Some(size.into());
        self
    }

    /// Sets whether each value falls back to a check or cross when it has no icon.
    #[must_use]
    pub fn boolean(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.component.icon_mut().boolean = condition.into();
        self
    }

    /// Enables boolean display and replaces the check for a true value.
    #[must_use]
    pub fn true_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.component.icon_mut().when_true.icon = Some(icon.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display without a fallback icon for true values.
    #[must_use]
    pub fn without_true_icon(mut self) -> Self {
        self.component.icon_mut().when_true.icon = Some(Prop::fixed(None));
        self.boolean(true)
    }

    /// Enables boolean display and replaces the cross for a false value.
    #[must_use]
    pub fn false_icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.component.icon_mut().when_false.icon = Some(icon.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display without a fallback icon for false values.
    #[must_use]
    pub fn without_false_icon(mut self) -> Self {
        self.component.icon_mut().when_false.icon = Some(Prop::fixed(None));
        self.boolean(true)
    }

    /// Enables boolean display and replaces the fallback color for true values.
    #[must_use]
    pub fn true_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.component.icon_mut().when_true.color = Some(color.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display and restores the default color for true values.
    #[must_use]
    pub fn without_true_color(mut self) -> Self {
        self.component.icon_mut().when_true.color = None;
        self.boolean(true)
    }

    /// Enables boolean display and replaces the fallback color for false values.
    #[must_use]
    pub fn false_color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.component.icon_mut().when_false.color = Some(color.into().optional());
        self.boolean(true)
    }

    /// Enables boolean display and restores the default color for false values.
    #[must_use]
    pub fn without_false_color(mut self) -> Self {
        self.component.icon_mut().when_false.color = None;
        self.boolean(true)
    }
}

impl From<IconEntry> for Component {
    fn from(entry: IconEntry) -> Self {
        entry.component.into_list_component()
    }
}

#[derive(Clone, Debug)]
pub(super) struct IconSettings {
    style: TextStyle,
    size: Option<Prop<IconSize>>,
    boolean: Prop<bool>,
    when_true: TextStyle,
    when_false: TextStyle,
    wrap: Prop<bool>,
    list_with_line_breaks: Prop<bool>,
}

impl IconSettings {
    pub(super) fn supports_local_items(&self) -> bool {
        self.boolean.is_local()
            && self.size.as_ref().is_none_or(Prop::is_local)
            && self.wrap.is_local()
            && self.list_with_line_breaks.is_local()
            && [&self.style, &self.when_true, &self.when_false]
                .into_iter()
                .all(TextStyle::is_local)
    }

    pub(super) async fn props(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let mut props = props
            .prop("wrap", &self.wrap, context)
            .await?
            .prop("listWithLineBreaks", &self.list_with_line_breaks, context)
            .await?
            .prop("openUrlInNewTab", &entry.open_url_in_new_tab, context)
            .await?;
        let Value::Array(values) = context.entry_state() else {
            return self.item(props, context, entry).await;
        };

        let mut items = Vec::with_capacity(values.len());
        for value in values {
            let context = item_context(context, value);
            let item = Props::new().insert("state", browser_number(value.clone()));
            items.push(Value::Object(
                self.item(item, &context, entry).await?.values,
            ));
        }
        props.values.insert("items".to_owned(), Value::Array(items));
        Ok(props
            .insert("tooltip", Value::Null)
            .insert("url", Value::Null))
    }

    async fn item(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let state = context.entry_state();
        let mut props = props
            .prop_map("url", &entry.url, context, non_empty)
            .await?;
        let live = props.expressions.contains_key("state");
        if state.is_null() && !live {
            if self.boolean.is_local() {
                props = props.prop("boolean", &self.boolean, context).await?;
            }
            return Ok(props.insert("tooltip", Value::Null));
        }

        let boolean = self.boolean.resolve(context).await?;
        let option = option_for(entry.enum_options(), state);
        if let Some(option) = option {
            props = props.insert("state", option.label());
        }
        let icon = self.style.icon(option);
        let color = self.style.color(option);
        let resolved_icon = icon.resolve(context).await?;
        let resolved_color = color.resolve(context).await?;
        let fallback_icon = icon.is_expression()
            || resolved_icon
                .as_ref()
                .is_none_or(|name| name.trim().is_empty());
        let fallback_color = color.is_expression() || resolved_color.is_none();
        props = props
            .resolved("boolean", boolean, &self.boolean, context)
            .resolved("icon", resolved_icon, &icon, context)
            .resolved("color", resolved_color, &color, context);
        if let Some(size) = &self.size {
            props = props.prop("size", size, context).await?;
        }
        props = props
            .prop_map("tooltip", &entry.tooltip, context, non_empty)
            .await?;

        if !boolean && !self.boolean.is_expression() {
            return Ok(props);
        }

        // The browser can switch branches only for a live state. Otherwise skip unused callbacks.
        let yes = match &props.values["state"] {
            Value::Bool(value) => *value,
            Value::Number(value) => value.as_f64() != Some(0.0),
            Value::String(value) => !value.is_empty() && value != "0",
            _ => false,
        };
        for (selected, style, icon_name, color_name) in [
            (yes, &self.when_true, "trueIcon", "trueColor"),
            (!yes, &self.when_false, "falseIcon", "falseColor"),
        ] {
            if !live && !selected {
                continue;
            }
            if fallback_icon && let Some(icon) = &style.icon {
                props = props
                    .prop_map(icon_name, icon, context, |name| {
                        name.map_or(Value::Bool(false), Value::String)
                    })
                    .await?;
            }
            if fallback_color && let Some(color) = &style.color {
                props = props.prop(color_name, color, context).await?;
            }
        }
        Ok(props)
    }
}

impl Default for IconSettings {
    fn default() -> Self {
        Self {
            style: TextStyle::default(),
            size: None,
            boolean: false.into(),
            when_true: TextStyle::default(),
            when_false: TextStyle::default(),
            wrap: true.into(),
            list_with_line_breaks: false.into(),
        }
    }
}
