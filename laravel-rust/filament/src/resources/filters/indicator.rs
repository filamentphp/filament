use serde_json::{Value, json};

use crate::props::Prop;
use crate::{Color, Context};

/// A label for an active filter, optionally removable one field at a time.
#[derive(Clone, Debug)]
pub struct Indicator {
    label: Prop<String>,
    removable: Prop<bool>,
    remove_field: Prop<Option<String>>,
    color: Prop<Option<Color>>,
}

impl Indicator {
    /// Creates a label that clears the entire filter when removed.
    #[must_use]
    pub fn new(label: impl Into<Prop<String>>) -> Self {
        Self {
            label: label.into(),
            removable: true.into(),
            remove_field: Prop::fixed(None),
            color: Prop::fixed(None),
        }
    }

    /// Replaces the displayed text.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self
    }

    /// Whether the user can remove this indicator.
    #[must_use]
    pub fn removable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.removable = condition.into();
        self
    }

    /// Clears only the named form field when removed.
    #[must_use]
    pub fn remove_field(mut self, name: impl Into<Prop<String>>) -> Self {
        self.remove_field = name.into().optional();
        self
    }

    /// Sets the indicator's color.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.color = color.into().optional();
        self
    }

    pub(super) async fn render(
        &self,
        context: &Context,
        name: &str,
    ) -> laravel::Result<Option<Value>> {
        let label = self.label.resolve(context).await?;
        if label.trim().is_empty() {
            return Ok(None);
        }
        Ok(Some(json!({
            "filter": name, "label": label, "removable": self.removable.resolve(context).await?,
            "removeField": self.remove_field.resolve(context).await?, "color": self.color.resolve(context).await?,
        })))
    }
}

impl From<String> for Indicator {
    fn from(label: String) -> Self {
        Self::new(label)
    }
}

impl From<&str> for Indicator {
    fn from(label: &str) -> Self {
        Self::new(label)
    }
}
