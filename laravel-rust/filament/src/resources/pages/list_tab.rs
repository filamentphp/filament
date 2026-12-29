use std::collections::BTreeMap;

use laravel::db::Condition;
use laravel::str::Str;
use serde_json::Value;

use crate::props::{self, Prop, Props};
use crate::{Context, IconPosition};

/// A predefined view of the resource table on a [`ListRecords`](crate::resources::pages::ListRecords) page.
#[derive(Clone, Debug, Default)]
pub struct ListTab {
    settings: Settings,
    pub(crate) list: Option<String>,
    pub(crate) condition: Option<Prop<Condition>>,
    has_badge: Option<Prop<bool>>,
    extra_attributes: Vec<Prop<BTreeMap<String, Value>>>,
}

impl ListTab {
    /// Uses the default list and derives the label from the tab key.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Uses the resource's named list, including its filters, sorting and pagination.
    #[must_use]
    pub fn list(mut self, name: impl Into<String>) -> Self {
        self.list = Some(name.into());
        self
    }

    /// Narrows the list with a condition or a callback that returns one for the current request.
    #[must_use]
    pub fn filter(mut self, condition: impl Into<Prop<Condition>>) -> Self {
        self.condition = Some(condition.into());
        self
    }

    /// Loads the record count after the page renders, before applying table filters or search.
    #[must_use]
    pub fn badge(self) -> Self {
        self.badge_when(true)
    }

    /// Controls whether to count the tab's records for this request.
    #[must_use]
    pub fn badge_when(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.has_badge = Some(condition.into());
        self
    }

    pub(crate) async fn has_badge(&self, context: &Context) -> laravel::Result<bool> {
        match &self.has_badge {
            Some(condition) => condition.resolve(context).await,
            None => Ok(false),
        }
    }

    /// Replaces the HTML attributes on the tab.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes = vec![attributes.into()];
        self
    }

    /// Adds HTML attributes, joining classes and replacing other attributes with the same name.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes.push(attributes.into());
        self
    }

    pub(crate) async fn props(&self, context: &Context, key: &str) -> laravel::Result<Value> {
        let mut props = Props::new().insert("key", key);
        if self.settings.label.is_none() {
            props = props.insert("label", key.replace(['_', '-'], " ").upper_first());
        }
        if self.has_badge(context).await? {
            props = props.insert("hasBadge", true);
        }
        if !self.extra_attributes.is_empty() {
            let attributes =
                props::attributes(&self.extra_attributes, None, context, context.state()).await?;
            props = props.insert("extraAttributes", attributes);
        }
        Ok(Value::Object(
            self.settings.render(props, context).await?.values,
        ))
    }
}

crate::schemas::optional_settings!(ListTab, Settings,
    /// Overrides the label generated from the key.
    label: String => "label",
    /// Displays an icon beside the label.
    icon: String => "icon",
    /// Places the icon before or after the label.
    icon_position: IconPosition => "iconPosition",
);

impl From<Condition> for Prop<Condition> {
    fn from(condition: Condition) -> Self {
        Self::fixed(condition)
    }
}
