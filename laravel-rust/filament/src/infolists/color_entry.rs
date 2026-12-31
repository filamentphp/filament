use serde_json::Value;

use super::entry::{ListSettings, Settings};
use super::{CopySettings, Entry};
use crate::props::{Prop, Props, non_empty};
use crate::resources::AttributeName;
use crate::schemas::{Component, CustomComponent};
use crate::{Attributes, Context};

/// Displays a color swatch or palette. Each swatch's tooltip and copy callbacks read
/// the original value from [`Context::entry_state`]. A URL or action applies to the palette.
#[derive(Clone, Debug)]
pub struct ColorEntry {
    component: Entry,
}

crate::entry_builders!(ColorEntry);
super::list_builders!(@wrap ColorEntry, color_mut);
super::list_builders!(@separator ColorEntry, color_mut);
super::copy_builders!(ColorEntry, color_mut);

impl ColorEntry {
    /// Selects a path or typed model column.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank, or a column is ambiguous.
    #[must_use]
    pub fn new(path: impl Into<AttributeName<String>>) -> Self {
        Self::custom(path, CustomComponent::new("color-entry", ()))
    }

    /// Selects the field and label of an attribute, keeping its raw color value.
    ///
    /// # Panics
    ///
    /// Panics if any segment of the name or the generated label is blank.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self::from_entry(Entry::custom_from_attribute(
            case,
            CustomComponent::new("color-entry", ()),
        ))
    }

    /// Adds the color entry's palette and copy settings to a custom component.
    ///
    /// # Panics
    ///
    /// Panics under the same conditions as [`Self::new`].
    #[must_use]
    pub fn custom(path: impl Into<AttributeName<String>>, component: CustomComponent) -> Self {
        Self::from_entry(Entry::custom(path.into().name, component))
    }

    fn from_entry(mut component: Entry) -> Self {
        component.color_mut();
        Self { component }
    }

    /// Shows only the first occurrence of each color from a resource's collection relationship.
    #[must_use]
    pub fn distinct_list(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.component.color_mut().distinct_list = condition.into();
        self
    }

    /// Copies this text instead of the original color. Takes text or a server callback.
    #[must_use]
    pub fn copyable_state(mut self, state: impl Into<Prop<String>>) -> Self {
        self.component.color_mut().copyable_state = Some(state.into());
        self
    }

    /// Restores copying the original color.
    #[must_use]
    pub fn without_copyable_state(mut self) -> Self {
        self.component.color_mut().copyable_state = None;
        self
    }
}

impl From<ColorEntry> for Component {
    fn from(entry: ColorEntry) -> Self {
        entry.component.into_list_component()
    }
}

#[derive(Clone, Debug)]
pub(super) struct ColorSettings {
    wrap: Prop<bool>,
    copy: CopySettings,
    copyable_state: Option<Prop<String>>,
    pub(super) separator: Option<Prop<String>>,
    pub(super) distinct_list: Prop<bool>,
}

impl ColorSettings {
    pub(super) fn can_display_state_in_browser(&self) -> bool {
        self.separator.is_none() && self.copyable_state.is_none()
    }

    pub(super) fn expression_problem(&self) -> Option<&'static str> {
        if self.distinct_list.is_expression() {
            return Some(
                "a color entry's distinct_list() takes a bool or a closure, not an expression",
            );
        }
        if self.separator.as_ref().is_some_and(Prop::is_expression) {
            return Some("a color entry's separator() takes text or a closure, not an expression");
        }
        self.copyable_state
            .as_ref()
            .is_some_and(Prop::is_expression)
            .then_some(
                "a color entry's copyable_state() takes text or a closure, not an expression",
            )
    }

    pub(super) fn supports_local_items(&self) -> bool {
        self.wrap.is_local() && self.copy.is_local()
    }

    pub(super) async fn props(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let props = props
            .prop("wrap", &self.wrap, context)
            .await?
            .prop("openUrlInNewTab", &entry.open_url_in_new_tab, context)
            .await?
            .prop_map("url", &entry.url, context, non_empty)
            .await?;
        if context.entry_state().is_null() && !props.expressions.contains_key("state") {
            return Ok(props.insert("tooltip", Value::Null));
        }

        self.item_props(props, context, entry).await
    }
}

impl ListSettings for ColorSettings {
    async fn item(
        &self,
        props: Props,
        context: &Context,
        entry: &Settings,
    ) -> laravel::Result<Props> {
        let props = props
            .prop_map("tooltip", &entry.tooltip, context, non_empty)
            .await?;
        let mut props = self.copy.props(props, context).await?;
        if props.values.contains_key("copyable")
            && let Some(state) = &self.copyable_state
        {
            props = props.insert("copyableState", state.resolve(context).await?);
        }
        Ok(props)
    }
}

impl Default for ColorSettings {
    fn default() -> Self {
        Self {
            wrap: true.into(),
            copy: CopySettings::default(),
            copyable_state: None,
            separator: None,
            distinct_list: false.into(),
        }
    }
}
