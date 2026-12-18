use super::Column;
use crate::Context;
use crate::resources::AttributeName;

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
}

crate::column_builders!(TextColumn);
