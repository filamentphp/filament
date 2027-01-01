use std::collections::BTreeMap;

use serde_json::{Value, json};

use super::Table;
use crate::props::{self, Prop};
use crate::resources::Record;
use crate::tables::IntoLayoutSetting;
use crate::{Color, Context};

pub(super) struct RecordStyles {
    color: Prop<Option<Color>>,
    classes: Prop<CssClasses>,
    attributes: Vec<Prop<BTreeMap<String, Value>>>,
    description: Prop<Option<String>>,
    is_striped: Prop<bool>,
}

impl RecordStyles {
    /// Whether a setting is a callback, which may read any of the record's attributes.
    pub(super) fn reads_records(&self) -> bool {
        !self.color.is_local()
            || !self.classes.is_local()
            || !self.description.is_local()
            || self
                .attributes
                .iter()
                .any(|attributes| !attributes.is_local())
    }

    pub(super) async fn is_striped(&self, context: &Context) -> laravel::Result<bool> {
        self.is_striped.resolve(context).await
    }

    /// Adds the row's `color`, `extraAttributes` and `description`, for a context with the row's
    /// record when a setting reads it.
    pub(super) async fn render(
        &self,
        context: &Context,
        result: &mut Value,
    ) -> laravel::Result<()> {
        if let Some(color) = self.color.resolve(context).await? {
            result["color"] = json!(color);
        }

        let mut attributes =
            props::attributes(&self.attributes, None, context, context.state()).await?;
        let mut classes = self.classes.resolve(context).await?.0;
        if !classes.is_empty() {
            if let Some(Value::String(class)) = attributes.get("class") {
                classes.push(class.clone());
            }
            attributes.insert("class".to_owned(), Value::String(classes.join(" ")));
        }
        if !attributes.is_empty() {
            result["extraAttributes"] = Value::Object(attributes);
        }

        if let Some(description) = self.description.resolve(context).await?
            && !description.trim().is_empty()
        {
            result["description"] = Value::String(description);
        }
        Ok(())
    }
}

impl Default for RecordStyles {
    fn default() -> Self {
        Self {
            color: Prop::fixed(None),
            classes: Prop::fixed(CssClasses::default()),
            attributes: Vec::new(),
            description: Prop::fixed(None),
            is_striped: false.into(),
        }
    }
}

impl<A> Table<A> {
    /// Tints each row with a color, or leaves a row unstyled when a callback returns `None`.
    #[must_use]
    pub fn record_color<Kind>(
        mut self,
        color: impl IntoLayoutSetting<Option<Color>, Record<String>, Kind>,
    ) -> Self {
        self.record_styles.color = color.into_layout_setting();
        self
    }

    /// Leaves the rows unstyled.
    #[must_use]
    pub fn without_record_color(mut self) -> Self {
        self.record_styles.color = Prop::fixed(None);
        self
    }

    /// Replaces the CSS classes of each row, which come before the classes of
    /// [`extra_record_attributes()`](Self::extra_record_attributes).
    #[must_use]
    pub fn record_classes<Kind>(
        mut self,
        classes: impl IntoLayoutSetting<CssClasses, Record<String>, Kind>,
    ) -> Self {
        self.record_styles.classes = classes.into_layout_setting();
        self
    }

    /// Removes the CSS classes of the rows.
    #[must_use]
    pub fn without_record_classes(mut self) -> Self {
        self.record_styles.classes = Prop::fixed(CssClasses::default());
        self
    }

    /// Replaces the HTML attributes of each row.
    #[must_use]
    pub fn extra_record_attributes<Kind>(
        mut self,
        attributes: impl IntoLayoutSetting<BTreeMap<String, Value>, Record<String>, Kind>,
    ) -> Self {
        self.record_styles.attributes.clear();
        self.merge_extra_record_attributes(attributes)
    }

    /// Merges HTML attributes of each row, joining classes and replacing other values.
    #[must_use]
    pub fn merge_extra_record_attributes<Kind>(
        mut self,
        attributes: impl IntoLayoutSetting<BTreeMap<String, Value>, Record<String>, Kind>,
    ) -> Self {
        self.record_styles
            .attributes
            .push(attributes.into_layout_setting());
        self
    }

    /// Describes each row to assistive technology, or no row when a callback returns `None` or
    /// blank text.
    #[must_use]
    pub fn record_description<Kind>(
        mut self,
        description: impl IntoLayoutSetting<Option<String>, Record<String>, Kind>,
    ) -> Self {
        self.record_styles.description = description.into_layout_setting();
        self
    }

    /// Removes the descriptions of the rows.
    #[must_use]
    pub fn without_record_description(mut self) -> Self {
        self.record_styles.description = Prop::fixed(None);
        self
    }

    /// Stripes alternate rows.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn striped(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "striped rows do not support form expressions"
        );
        self.record_styles.is_striped = condition;
        self
    }
}

/// CSS classes for a row: a class, a list of classes, or classes paired with whether each applies.
/// Empty classes are ignored.
#[derive(Clone, Debug, Default)]
pub struct CssClasses(Vec<String>);

impl CssClasses {
    fn new(classes: impl IntoIterator<Item = String>) -> Self {
        Self(
            classes
                .into_iter()
                .filter(|class| !class.is_empty())
                .collect(),
        )
    }

    fn conditional<S: Into<String>>(classes: impl IntoIterator<Item = (S, bool)>) -> Self {
        Self::new(
            classes
                .into_iter()
                .filter_map(|(class, condition)| condition.then(|| class.into())),
        )
    }
}

impl From<&str> for CssClasses {
    fn from(class: &str) -> Self {
        Self::new([class.to_owned()])
    }
}

impl From<String> for CssClasses {
    fn from(class: String) -> Self {
        Self::new([class])
    }
}

impl<const N: usize> From<[&str; N]> for CssClasses {
    fn from(classes: [&str; N]) -> Self {
        Self::new(classes.map(str::to_owned))
    }
}

impl<const N: usize> From<[String; N]> for CssClasses {
    fn from(classes: [String; N]) -> Self {
        Self::new(classes)
    }
}

impl From<Vec<&str>> for CssClasses {
    fn from(classes: Vec<&str>) -> Self {
        Self::new(classes.into_iter().map(str::to_owned))
    }
}

impl From<Vec<String>> for CssClasses {
    fn from(classes: Vec<String>) -> Self {
        Self::new(classes)
    }
}

impl<S: Into<String>, const N: usize> From<[(S, bool); N]> for CssClasses {
    fn from(classes: [(S, bool); N]) -> Self {
        Self::conditional(classes)
    }
}

impl<S: Into<String>> From<Vec<(S, bool)>> for CssClasses {
    fn from(classes: Vec<(S, bool)>) -> Self {
        Self::conditional(classes)
    }
}

impl<T: Into<Self>> From<Option<T>> for CssClasses {
    fn from(classes: Option<T>) -> Self {
        classes.map_or_default(Into::into)
    }
}
