use super::Column;
use crate::resources::AttributeName;
use crate::{Attributes, Context};

/// Displays an attribute or computed value as plain text.
#[derive(Debug)]
pub struct TextColumn<A = Context> {
    column: Column<A>,
}

impl<A> TextColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "text-column"),
        }
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label.
    /// It's sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self {
            column: Column::custom_from_attribute(case, "text-column"),
        }
    }
}

crate::column_builders!(TextColumn);
