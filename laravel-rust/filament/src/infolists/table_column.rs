use serde_json::{Value, json};

use crate::props::{Prop, non_empty};
use crate::{Alignment, Context};

/// One header, in the same order as the components of a [`RepeatableEntry`](super::RepeatableEntry) item.
#[derive(Clone, Debug)]
pub struct TableColumn {
    label: Prop<String>,
    hidden_header_label: Prop<bool>,
    wrap_header: Prop<bool>,
    alignment: Prop<Alignment>,
    width: Prop<String>,
}

impl TableColumn {
    /// Creates a visible, start-aligned column with a nonblank accessible label.
    #[must_use]
    pub fn new(label: impl Into<Prop<String>>) -> Self {
        Self {
            label: label.into(),
            hidden_header_label: false.into(),
            wrap_header: false.into(),
            alignment: Alignment::Start.into(),
            width: String::new().into(),
        }
    }

    /// Visually hides the label, retaining it for assistive technology.
    #[must_use]
    pub fn hidden_header_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden_header_label = hidden.into();
        self
    }

    /// Allows the header text to wrap.
    #[must_use]
    pub fn wrap_header(mut self, wrap: impl Into<Prop<bool>>) -> Self {
        self.wrap_header = wrap.into();
        self
    }

    /// Sets the column alignment.
    #[must_use]
    pub fn alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.alignment = alignment.into();
        self
    }

    /// Sets a CSS width, or an empty string for automatic sizing.
    #[must_use]
    pub fn width(mut self, width: impl Into<Prop<String>>) -> Self {
        self.width = width.into();
        self
    }

    pub(super) async fn render(&self, context: &Context) -> laravel::Result<Value> {
        let label = self.label.resolve(context).await?;
        if label.trim().is_empty() {
            return Err(laravel::Error::msg(
                "a table column label must not be blank",
            ));
        }
        Ok(json!({
            "label": label,
            "hiddenHeaderLabel": self.hidden_header_label.resolve(context).await?,
            "wrapHeader": self.wrap_header.resolve(context).await?,
            "alignment": self.alignment.resolve(context).await?,
            "width": non_empty(self.width.resolve(context).await?),
        }))
    }
}

impl From<Vec<TableColumn>> for Prop<Vec<TableColumn>> {
    fn from(columns: Vec<TableColumn>) -> Self {
        Self::fixed(columns)
    }
}

impl<const N: usize> From<[TableColumn; N]> for Prop<Vec<TableColumn>> {
    fn from(columns: [TableColumn; N]) -> Self {
        Self::fixed(columns.into())
    }
}
