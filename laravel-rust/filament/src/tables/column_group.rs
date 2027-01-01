use serde_json::{Value, json};

use super::column::render_heading;
use super::layout::Layout;
use super::{Column, IntoColumns};
use crate::props::Prop;
use crate::{Alignment, Context};

/// A heading shared by several adjacent columns. List it in the table's columns. A table with a
/// layout component such as a [`Stack`](super::Stack) has no headings, so there it contributes
/// only its columns.
#[derive(Debug)]
pub struct ColumnGroup<A = Context> {
    header: ColumnGroupHeader,
    columns: Vec<Column<A>>,
}

impl<A> ColumnGroup<A> {
    crate::column_header_builders!(@alignment);

    /// Creates a group with this heading and no columns.
    #[must_use]
    pub fn new(label: impl Into<Prop<String>>) -> Self {
        Self {
            header: ColumnGroupHeader {
                label: label.into(),
                alignment: Alignment::Start.into(),
                wrap_header: false.into(),
            },
            columns: Vec::new(),
        }
    }

    /// Replaces the heading.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.header.label = label.into();
        self
    }

    /// Replaces the columns in display order.
    ///
    /// # Panics
    /// Panics for a layout component or another column group.
    #[must_use]
    pub fn columns<Kind>(mut self, columns: impl IntoColumns<A, Kind>) -> Self {
        self.columns = columns
            .into_columns()
            .into_iter()
            .map(|column| {
                column
                    .into_column()
                    .expect("a column group holds only columns")
            })
            .collect();
        self
    }

    fn header(&mut self) -> &mut ColumnGroupHeader {
        &mut self.header
    }
}

#[derive(Debug)]
pub(super) struct ColumnGroupHeader {
    label: Prop<String>,
    pub alignment: Prop<Alignment>,
    pub wrap_header: Prop<bool>,
}

impl ColumnGroupHeader {
    pub async fn render(&self, context: &Context) -> laravel::Result<Value> {
        let mut result = json!({"label": self.label.resolve(context).await?});
        render_heading(context, &self.alignment, &self.wrap_header, &mut result).await?;
        Ok(result)
    }
}

impl<A> From<ColumnGroup<A>> for Layout<Column<A>> {
    fn from(group: ColumnGroup<A>) -> Self {
        Self::column_group(group.header, group.columns)
    }
}
