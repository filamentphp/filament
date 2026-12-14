use serde_json::{Map, Value, json};

use crate::props::{Prop, non_empty};
use crate::{Alignment, Context};

/// One header in a [`Repeater`](crate::forms::Repeater) or
/// [`RepeatableEntry`](crate::infolists::RepeatableEntry) table, in item schema order.
#[derive(Clone, Debug)]
pub struct TableColumn {
    label: Prop<String>,
    hidden_header_label: Prop<bool>,
    required: Prop<bool>,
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
            required: false.into(),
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

    /// Marks the header as required without changing any field's validation.
    #[must_use]
    pub fn mark_as_required(mut self, required: impl Into<Prop<bool>>) -> Self {
        self.required = required.into();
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

    async fn render(&self, context: &Context) -> laravel::Result<Value> {
        let label = self.label.resolve(context).await?;
        if label.trim().is_empty() {
            return Err(laravel::Error::msg(
                "a table column label must not be blank",
            ));
        }
        let mut header = json!({
            "label": label,
            "hiddenHeaderLabel": self.hidden_header_label.resolve(context).await?,
            "wrapHeader": self.wrap_header.resolve(context).await?,
            "alignment": self.alignment.resolve(context).await?,
            "width": non_empty(self.width.resolve(context).await?),
        });
        if self.required.resolve(context).await? {
            header["required"] = Value::Bool(true);
        }
        Ok(header)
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

impl Prop<Vec<TableColumn>> {
    // Headers aren't browser expressions, even when the cells below them are.
    pub(crate) fn has_fixed_headers(&self) -> bool {
        self.value().is_some_and(|columns| {
            columns.iter().all(|column| {
                column.label.value().is_some()
                    && column.hidden_header_label.value().is_some()
                    && column.required.value().is_some()
                    && column.wrap_header.value().is_some()
                    && column.alignment.value().is_some()
                    && column.width.value().is_some()
            })
        })
    }

    pub(crate) fn validate_item_schema(
        &self,
        components: usize,
        props: Option<&Map<String, Value>>,
    ) -> laravel::Result<()> {
        let columns = match props {
            Some(props) => props
                .get("table")
                .and_then(Value::as_array)
                .map_or(0, Vec::len),
            None => self.value().map_or(0, Vec::len),
        };
        if columns != 0 && columns != components {
            return Err(laravel::Error::msg(
                "a table needs one column per item component",
            ));
        }
        Ok(())
    }

    pub(crate) async fn headers(&self, context: &Context) -> laravel::Result<Option<Vec<Value>>> {
        let columns = self.resolve(context).await?;
        let mut headers = Vec::with_capacity(columns.len());
        for column in &columns {
            headers.push(column.render(context).await?);
        }
        Ok((!headers.is_empty()).then_some(headers))
    }
}
