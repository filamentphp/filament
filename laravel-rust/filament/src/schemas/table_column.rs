use serde_json::{Map, Value, json};

use crate::props::{Prop, non_empty};
use crate::{Alignment, Context, VerticalAlignment};

/// One header in a [`Repeater`](crate::forms::Repeater) or
/// [`RepeatableEntry`](crate::infolists::RepeatableEntry) table, in item schema order.
#[derive(Clone, Debug)]
pub struct TableColumn {
    label: Prop<String>,
    hidden_header_label: Prop<bool>,
    required: Prop<bool>,
    wrap_header: Prop<bool>,
    alignment: Prop<Alignment>,
    vertical_alignment: Prop<VerticalAlignment>,
    width: Prop<String>,
}

/// A [`TableColumn::width`] or a table [`Column`](crate::tables::Column)'s width: a CSS width
/// such as `"12rem"`, a number of pixels such as `120`, a closure or an expression, or `""` for
/// automatic sizing.
#[derive(Clone, Debug)]
pub struct TableColumnWidth(#[doc(hidden)] pub Prop<String>);

impl<T: Into<Prop<String>>> From<T> for TableColumnWidth {
    fn from(width: T) -> Self {
        Self(width.into())
    }
}

impl From<u32> for TableColumnWidth {
    fn from(pixels: u32) -> Self {
        Self(Prop::fixed(format!("{pixels}px")))
    }
}

macro_rules! alignment_shortcut {
    ($name:ident, $field:ident, $value:expr, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name(mut self) -> Self {
            self.$field = $value.into();
            self
        }
    };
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
            vertical_alignment: VerticalAlignment::Start.into(),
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

    alignment_shortcut!(
        align_start,
        alignment,
        Alignment::Start,
        "Aligns the column to the start."
    );
    alignment_shortcut!(
        align_center,
        alignment,
        Alignment::Center,
        "Centers the column."
    );
    alignment_shortcut!(
        align_end,
        alignment,
        Alignment::End,
        "Aligns the column to the end."
    );
    alignment_shortcut!(
        align_left,
        alignment,
        Alignment::Left,
        "Aligns the column to the left."
    );
    alignment_shortcut!(
        align_right,
        alignment,
        Alignment::Right,
        "Aligns the column to the right."
    );
    alignment_shortcut!(
        align_justify,
        alignment,
        Alignment::Justify,
        "Justifies the column."
    );
    alignment_shortcut!(
        align_between,
        alignment,
        Alignment::Between,
        "Spreads the column's content."
    );

    /// Sets where the column's cells sit vertically. Defaults to [`VerticalAlignment::Start`].
    #[must_use]
    pub fn vertical_alignment(mut self, alignment: impl Into<Prop<VerticalAlignment>>) -> Self {
        self.vertical_alignment = alignment.into();
        self
    }

    alignment_shortcut!(
        vertically_align_start,
        vertical_alignment,
        VerticalAlignment::Start,
        "Aligns the column's cells to the top."
    );
    alignment_shortcut!(
        vertically_align_center,
        vertical_alignment,
        VerticalAlignment::Center,
        "Centers the column's cells vertically."
    );
    alignment_shortcut!(
        vertically_align_end,
        vertical_alignment,
        VerticalAlignment::End,
        "Aligns the column's cells to the bottom."
    );

    /// Sets a CSS width such as `"12rem"`, a number of pixels such as `120`, or `""` for
    /// automatic sizing.
    #[must_use]
    pub fn width(mut self, width: impl Into<TableColumnWidth>) -> Self {
        self.width = width.into().0;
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
            "verticalAlignment": self.vertical_alignment.resolve(context).await?,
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
                    && column.vertical_alignment.value().is_some()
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
